<?php

declare(strict_types=1);

// Local source/template checks only. No Ansible, inventory, runtime .env, kernel or clients.
require dirname(__DIR__, 2).'/museumplus-oai-adapter/vendor/autoload.php';

use App\Import\MuseumPlusSearch;
use App\Oai\BasicAuth;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigTest;

$_ENV = $_SERVER = [];
$role = dirname(__DIR__).'/roles/museumplus-oai-adapter';
$tasks = Yaml::parse(file_get_contents($role.'/tasks/main.yml'));
$example = Yaml::parse(file_get_contents($role.'/examples/host-vars-additions.yml'))['museumplus_oai_adapter'];
function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function task(string $name): array
{
    global $tasks;
    foreach ($tasks as $task) if ($task['name'] === $name) return $task;
    throw new RuntimeException('Missing task: '.$name);
}

// Compare the template with local production-mode YAML, without booting
// Symfony or resolving any variables from the machine running this test.
function checkRequiredEnvironment(array $configuration, array $env, string $file): void
{
    foreach ($configuration as $key => $value) {
        if (is_string($key) && str_starts_with($key, 'when@') && $key !== 'when@prod') continue;
        if (is_array($value)) {
            checkRequiredEnvironment($value, $env, $file);
        } elseif (is_string($value)) {
            preg_match_all('/%env\(([^)]+)\)%/', $value, $matches);
            foreach ($matches[1] as $expression) {
                if (str_contains($expression, 'default:')) continue;
                $parts = explode(':', $expression);
                $name = end($parts);
                check(array_key_exists($name, $env), 'Missing required variable '.$name.' from '.$file);
            }
        }
    }
}

// Exercise the common Jinja/Twig expression subset with equivalent filters.
// This is not an Ansible syntax-check or a remote execution test.
$twig = new Environment(new ArrayLoader(), ['strict_variables'=>true, 'autoescape'=>false]);
$twig->addFilter(new TwigFilter('bool', static fn(mixed $value): bool => filter_var($value, FILTER_VALIDATE_BOOLEAN)));
$twig->addFilter(new TwigFilter('string', static fn (mixed $v): string => (string) $v));
$twig->addFilter(new TwigFilter('replace', static fn (string $v, string $from, string $to): string => str_replace($from, $to, $v)));
$twig->addFilter(new TwigFilter('urlencode', static fn (mixed $v): string => str_replace('%2F', '/', rawurlencode((string) $v))));
$twig->addFilter(new TwigFilter('ternary', static fn (bool $value, mixed $yes, mixed $no): mixed => $value ? $yes : $no));
$twig->addFilter(new TwigFilter('to_json', static fn (array $value): string => json_encode($value, JSON_THROW_ON_ERROR)));
$twig->addFilter(new TwigFilter('dict2items', static function (array $value): array {
    $items = [];
    foreach ($value as $key => $entry) $items[] = ['key' => $key, 'value' => $entry];
    return $items;
}));
$twig->addFilter(new TwigFilter('difference', array_diff(...)));
$twig->addTest(new TwigTest('sequence', static fn (mixed $v): bool => is_array($v) || is_string($v)));
$twig->addTest(new TwigTest('mapping', static fn (mixed $v): bool => is_array($v) && !array_is_list($v)));
$twig->addTest(new TwigTest('string', is_string(...)));
$twig->addTest(new TwigTest('integer', is_int(...)));
$twig->addTest(new TwigTest('match', static fn (string $v, string $pattern): bool => preg_match('~'.$pattern.'~D', $v) === 1));
$config = [
    'app_secret'=>'fake-${UNCHANGED}-"quoted"-é\'',
    'mysql'=>['username'=>'test/u@ser', 'password'=>'fake/$@:#?% "quote"', 'hostname'=>'database.invalid', 'port'=>3306, 'database'=>'fake-db'],
    'museumplus'=>[
        'export_url'=>'https://museumplus.invalid/export?example=1&next=2',
        'username'=>'test@example.invalid', 'password'=>'fake-${UNCHANGED}-"quoted"-é\\path',
        'timeout_seconds'=>180, 'webpublication_ids'=>['101', 202],
        // Publication IDs take precedence over organisation codes.
        'search_field_path'=>'ObjCategoryVoc', 'search_operand'=>'999', 'org_units'=>['org_1_Test'],
    ],
    'nginx'=>['redirect_to_https'=>true],
    'oai'=>['identifier_prefix'=>'test:', 'default_set_spec'=>'vkc', 'users'=>[
        'vkc-uat'=>['sets'=>['vkc'], 'password_hash'=>password_hash('fake-vkc-uat', PASSWORD_BCRYPT, ['cost'=>4])],
        'hero'=>['sets'=>['mskObj','muzee','musea_brugge'], 'password_hash'=>password_hash('fake-hero', PASSWORD_BCRYPT, ['cost'=>4])],
    ]],
];
$environmentTask = task('Copy .env for MuseumPlus OAI adapter');
$template = $twig->createTemplate(file_get_contents($role.'/templates/'.$environmentTask['template']['src']));
$rendered = $template->render(['museumplus_oai_adapter'=>$config, 'mariadb_version'=>'12.1.1']);
$env = (new Dotenv())->parse($rendered);
$adapterConfig = dirname(__DIR__, 2).'/museumplus-oai-adapter/config';
foreach (task('Check required MuseumPlus mapping and raw storage files')['loop'] as $file) {
    check(is_file(dirname($adapterConfig).'/'.$file), 'Deployment requires a missing adapter file: '.$file);
}
foreach ([$adapterConfig.'/services.yaml', ...glob($adapterConfig.'/packages/*.yaml')] as $file) {
    checkRequiredEnvironment(Yaml::parse(file_get_contents($file)), $env, basename($file));
}
check($env['APP_ENV'] === 'prod' && $env['APP_DEBUG'] === '0', 'Wrong runtime mode.');
check($env['APP_SECRET'] === $config['app_secret'] && $env['MUSEUMPLUS_PASSWORD'] === $config['museumplus']['password'], 'Template quoting changed a synthetic secret.');
foreach (['export_url','username','timeout_seconds'] as $key) {
    check($env['MUSEUMPLUS_'.strtoupper($key)] === (string) $config['museumplus'][$key], 'Lost setting '.$key);
}
check($env['MUSEUMPLUS_OAI_IDENTIFIER_PREFIX'] === 'test:' && $env['MUSEUMPLUS_DEFAULT_SET_SPEC'] === 'vkc', 'Lost internal storage settings.');
$users = json_decode($env['MUSEUMPLUS_OAI_USERS'], true, flags: JSON_THROW_ON_ERROR);
check($users === $config['oai']['users'] && !str_contains($rendered, 'fake-hero'), 'Basic Auth hashes or allowed sets lost during deployment.');
$dsn = parse_url($env['DATABASE_URL']);
check(rawurldecode($dsn['user']) === $config['mysql']['username'] && rawurldecode($dsn['pass']) === $config['mysql']['password'], 'Database credentials were not URL-encoded correctly.');
check($dsn['host'] === 'database.invalid' && str_contains($dsn['query'], '12.1.1-MariaDB'), 'Wrong database URL.');
check($example['museumplus'] === ['webpublication_ids'=>[], 'org_units'=>[]], 'Host example must leave the filters empty.');
check(MuseumPlusSearch::parsePublicationIds($env['MUSEUMPLUS_WEBPUBLICATION_IDS']) === ['101', '202'], 'Publication IDs lost during template rendering.');
foreach (['MUSEUMPLUS_ORG_UNITS','MUSEUMPLUS_SEARCH_FIELD_PATH','MUSEUMPLUS_SEARCH_OPERAND'] as $legacy) check(!array_key_exists($legacy, $env), 'Legacy filter still emitted: '.$legacy);
$doc = new DOMDocument();
check($doc->loadXML(MuseumPlusSearch::xml(MuseumPlusSearch::parsePublicationIds($env['MUSEUMPLUS_WEBPUBLICATION_IDS']), 1000, 0), LIBXML_NONET), 'Invalid generated filter.');
$xpath = new DOMXPath($doc);
$xpath->registerNamespace('s', 'http://www.zetcom.com/ria/ws/module/search');
check($xpath->evaluate('count(//s:expert/s:or/s:equalsField[@fieldPath="ObjWebPublicationGrp.WebPublicationVoc"])') === 2.0, 'Publication flags are not OR alternatives.');
check($xpath->evaluate('count(//s:and | //s:equalsField[@fieldPath="__orgUnit" or @fieldPath="ObjCategoryVoc"])') === 0.0, 'Legacy filters still restrict the request.');
// Exercise validation in deployment order with synthetic host settings.
$validationTasks = [
    task('Validate MuseumPlus webpublication filter'),
    task('Validate MuseumPlus webpublication IDs'),
    task('Validate MuseumPlus organisation filter'),
    task('Validate MuseumPlus organisation codes'),
];
function allowsSettings(Environment $twig, array $validationTasks, array $configuration): bool
{
    $variables = ['museumplus_oai_adapter'=>$configuration];
    foreach ($validationTasks as $task) {
        if (isset($task['when']) && $twig->createTemplate('{% if '.$task['when'].' %}yes{% endif %}')->render($variables) !== 'yes') {
            continue;
        }
        $checks = '{% if not (('.implode(') and (', $task['assert']['that']).')) %}invalid{% endif %}';
        if (isset($task['loop'])) {
            $items = trim(substr($task['loop'], 2, -2));
            $checks = '{% for item in '.$items.' %}'.$checks.'{% endfor %}';
        }
        if ($twig->createTemplate($checks)->render($variables) !== '') {
            return false;
        }
    }

    return true;
}

$accessChecks = [
    task('Require HTTPS and adapter-managed OAI accounts'),
    task('Validate OAI account names, bcrypt hashes and allowed sets'),
];
check(allowsSettings($twig, $accessChecks, $config), 'Valid HTTPS and OAI users rejected.');
$example['oai']['users']['example-hub']['password_hash'] = $users['vkc-uat']['password_hash'];
check(allowsSettings($twig, $accessChecks, $example), 'Invalid example OAI account.');
foreach ([
    ['nginx'=>['redirect_to_https'=>false]],
    ['nginx'=>['redirect_to_https'=>true, 'auth_basic'=>'shared']],
    ['oai'=>['users'=>[]]],
    ['oai'=>['users'=>['bad:name'=>$users['hero']]]],
    ['oai'=>['users'=>['bad'=>['password_hash'=>'plaintext','sets'=>['vkc']]]]],
    ['oai'=>['users'=>['bad'=>['password'=>'fake']+$users['hero']]]],
    ['oai'=>['users'=>['bad'=>['sets'=>[]]+$users['hero']]]],
    ['oai'=>['users'=>['bad'=>['sets'=>'vkc']+$users['hero']]]],
    ['oai'=>['users'=>['bad'=>['sets'=>['mskobj']]+$users['hero']]]],
] as $invalid) {
    check(!allowsSettings($twig, $accessChecks, $invalid + $config), 'Unsafe OAI settings accepted.');
}
// Match the two adapter configurations to their six clients using only synthetic INIs.
$production = $config;
$production['oai']['users'] = [];
foreach (['vkc-prod'=>'vkc', 'mskgent'=>'mskObj', 'muzee'=>'muzee', 'museabrugge'=>'musea_brugge'] as $name=>$set) {
    $production['oai']['users'][$name] = [
        'password_hash'=>password_hash('fake-'.$name, PASSWORD_BCRYPT, ['cost'=>4]),
        'sets'=>[$set],
    ];
}
check(allowsSettings($twig, $accessChecks, $production), 'Valid production account layout rejected.');
$prodEnv = (new Dotenv())->parse($template->render(['museumplus_oai_adapter'=>$production, 'mariadb_version'=>'12.1.1']));
$uat = new BasicAuth($users);
$prod = new BasicAuth(json_decode($prodEnv['MUSEUMPLUS_OAI_USERS'], true, flags: JSON_THROW_ON_ERROR));
$ini = $twig->createTemplate(explode('[Fixer]', file_get_contents($role.'/../datahub-pipeline/templates/datahub.ini'))[0]);
foreach ($users + $production['oai']['users'] as $name=>$account) {
    [$expected, $other] = isset($users[$name]) ? [$uat, $prod] : [$prod, $uat];
    foreach ($account['sets'] as $set) {
        $eiz = ['url'=>'https://adapter.invalid/oai', 'username'=>$name, 'password'=>'fake-'.$name];
        if ($name !== 'hero') $eiz['set'] = $set;
        $renderedIni = $ini->render([
            'datahub_pipeline'=>['dir'=>'/example', 'eiz'=>$eiz],
            'harvest'=>['value'=>$name === 'hero' ? ['set'=>$set] : []],
        ]);
        $client = parse_ini_string($renderedIni, true, INI_SCANNER_RAW)['plugin_importer_EIZ'];
        $login = Request::create($client['endpoint'], server: [
            'HTTP_AUTHORIZATION'=>'Basic '.base64_encode($client['username'].':'.$client['password']),
        ]);
        $sets = $expected->authenticate($login);
        check(is_array($sets) && in_array($client['set'], $sets, true) && count($sets) === count($account['sets']), 'Wrong OAI scope for '.$name);
        check($other->authenticate($login)->getStatusCode() === 401, 'Cross-environment login accepted.');
    }
}
echo "PASS: HTTPS, bcrypt and set validation, six client logins, eight INIs and isolated environments\n";

foreach ([
    [[], false], [['webpublication_ids'=>[]], false], [['webpublication_ids'=>'101,202'], false],
    [['webpublication_ids'=>['named'=>'101']], false], [['webpublication_ids'=>['101',202]], true],
    [['webpublication_ids'=>['0']], false], [['webpublication_ids'=>['Extranet']], false],
    [['webpublication_ids'=>[true]], false], [['webpublication_ids'=>[1.5]], false],
    [['webpublication_ids'=>['101"/><or>']], false], [['webpublication_ids'=>['101']], true],
    [['org_units'=>['org_1_Test']], true],
    [['webpublication_ids'=>[], 'org_units'=>['org_1_Test', 'org_2_Test']], true],
    [['webpublication_ids'=>['101'], 'org_units'=>'unused'], true],
    [['webpublication_ids'=>['invalid'], 'org_units'=>['org_1_Test']], false],
    [['org_units'=>[]], false], [['org_units'=>'org_1_Test'], false],
    [['org_units'=>['named'=>'org_1_Test']], false], [['org_units'=>[101]], false],
    [['org_units'=>['org_1_Test"/><or>']], false],
] as [$settings, $expected]) {
    $allowed = allowsSettings($twig, $validationTasks, ['museumplus'=>$settings]);
    check($allowed === $expected, 'Filter configuration guard failed for '.json_encode($settings));
    if (!$allowed) {
        continue;
    }

    $filterConfig = $config;
    unset($filterConfig['museumplus']['webpublication_ids'], $filterConfig['museumplus']['org_units']);
    $filterConfig['museumplus'] = array_replace($filterConfig['museumplus'], $settings);
    $env = (new Dotenv())->parse($template->render(['museumplus_oai_adapter'=>$filterConfig, 'mariadb_version'=>'12.1.1']));
    if (!empty($settings['webpublication_ids'])) {
        check($env['MUSEUMPLUS_WEBPUBLICATION_IDS'] === implode(',', $settings['webpublication_ids']) && !isset($env['MUSEUMPLUS_ORG_UNITS']), 'Template must only emit publication IDs when present.');
    } else {
        check($env['MUSEUMPLUS_ORG_UNITS'] === implode(',', $settings['org_units']) && !isset($env['MUSEUMPLUS_WEBPUBLICATION_IDS']), 'Template must only emit organisation codes when publication IDs are absent.');
    }
}

echo "PASS: settings, synthetic secret quoting, DSN, publication precedence, organisation fallback and invalid lists\n";

$guards = task('Check raw archives can be preserved without overwriting')['assert']['that'];
$root = '/opt/.repos/adapter';
$missing = ['exists'=>false];
$directory = ['exists'=>true, 'isdir'=>true, 'islnk'=>false];
$link = ['exists'=>true, 'isdir'=>false, 'islnk'=>true, 'lnk_source'=>$root.'/shared/museumplus-raw'];
foreach ([
    [$missing, $missing, true], [$directory, $missing, true], [$missing, $directory, true],
    [$link, $directory, true], [$directory, $directory, false], [$missing, $link, false],
    [array_replace($link, ['lnk_source'=>'/unexpected/archive']), $directory, false],
] as [$existing, $shared, $expected]) {
    $allowed = true;
    foreach ($guards as $guard) {
        $allowed = $allowed && $twig->createTemplate('{% if '.$guard.' %}yes{% endif %}')->render([
            'museumplus_raw_existing'=>['stat'=>$existing], 'museumplus_raw_shared'=>['stat'=>$shared],
            'museumplus_oai_adapter'=>['repo_dir'=>$root],
        ]) === 'yes';
    }
    check($allowed === $expected, 'Raw migration guard failed for '.json_encode([$existing, $shared]));
}
check(!in_array('museumplus-raw', task('Delete existing MuseumPlus OAI adapter var folders')['with_items'], true), 'Raw archive entered the deletion loop.');
check(task('Link persistent MuseumPlus raw archive')['file']['force'] === false, 'Raw link could overwrite existing data.');
check(in_array('--no-clobber', task('Preserve existing raw files in the shared archive')['command']['argv'], true), 'Raw move could overwrite a shared archive.');
check($environmentTask['template']['src'] === 'adapter-env.j2', 'Deployment does not use the tested template.');
check($environmentTask['no_log'] === true && $environmentTask['diff'] === false, 'Template may expose settings in output.');
check(isset(task('Schedule MuseumPlus import independently of the shared pipeline')['cron']), 'Missing dedicated schedule.');
check(task('Remove the previous MuseumPlus entry from the shared import script')['lineinfile']['state'] === 'absent', 'Old scheduled entry was not retired.');
echo "PASS: raw archive migration/conflict guards, protected template and separate import schedule\n";

// Cached containers from the previous vendor tree must be removed before booting Symfony.
$order = array_flip(array_column($tasks, 'name'));
$install = 'Install MuseumPlus OAI adapter through composer';
$environment = 'Copy .env for MuseumPlus OAI adapter';
$removeCache = 'Remove old MuseumPlus Symfony cache without booting the application';
$createCache = 'Recreate MuseumPlus Symfony cache folder';
$scripts = 'Run MuseumPlus OAI adapter Composer post-install scripts';
$migrations = 'Run MuseumPlus OAI adapter migrations';
check(str_contains(task($install)['command'], '--no-scripts'), 'Composer may boot Symfony with an old cached container.');
check($order[$install] < $order[$environment] && $order[$environment] < $order[$removeCache]
    && $order[$removeCache] < $order[$createCache] && $order[$createCache] < $order[$scripts]
    && $order[$scripts] < $order[$migrations], 'Cache cleanup/configuration must finish before scripts and migrations boot Symfony.');
$cache = '{{ museumplus_oai_adapter.repo_dir }}/shared/cache';
check(task($removeCache)['file'] === ['path'=>$cache, 'state'=>'absent'], 'Cache cleanup must target only the shared cache, without booting the application.');
check(task($createCache)['file'] === [
    'path'=>$cache, 'state'=>'directory', 'mode'=>'0775',
    'owner'=>'{{ application_user }}', 'group'=>'{{ php.group }}',
], 'Shared cache must be writable by the application after cleanup.');
check(task($scripts)['environment'] === ['APP_ENV'=>'prod', 'APP_DEBUG'=>'0'], 'Post-install scripts must rebuild the production cache.');
check(!isset($order['Clear MuseumPlus OAI adapter prod cache']), 'Redundant cache clear remains after the post-install scripts.');
echo "PASS: install without scripts, configure environment, remove/recreate shared cache, then run scripts and migrations\n";
