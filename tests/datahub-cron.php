<?php
declare(strict_types=1);

// Offline template checks. No inventory, application bootstrap or network.
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;

$vendor = dirname(__DIR__, 2) . '/iiif-condition-reports/vendor';
require $vendor . '/composer/ClassLoader.php';
$loader = new Composer\Autoload\ClassLoader();
$loader->addPsr4('Symfony\\Component\\Yaml\\', $vendor . '/symfony/yaml');
$loader->addPsr4('Twig\\', $vendor . '/twig/twig/src');
$loader->register();

function check(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function taskWith(array $tasks, string $field): array
{
    foreach ($tasks as $task) {
        if (isset($task['vars'][$field])) return $task;
    }
    throw new RuntimeException("No task with $field");
}

$roles = dirname(__DIR__).'/roles';
$read = static fn(string $path) => Yaml::parse(file_get_contents("$roles/$path"));
$twig = new Environment(new ArrayLoader(), ['strict_variables' => true, 'autoescape' => false]);
$twig->addFilter(new TwigFilter('bool', static fn($value) => filter_var($value, FILTER_VALIDATE_BOOLEAN)));
$twig->addFilter(new TwigFilter('quote', static fn($s) => preg_match('~^[a-zA-Z0-9_./-]+$~D', $s) ? $s : "'".str_replace("'", "'\"'\"'", $s)."'"));
$twig->addFilter(new TwigFilter('regex_replace', static fn($s, $pattern, $to) => preg_replace("~$pattern~", $to, $s)));
$twig->addFilter(new TwigFilter('splitext', static function ($path) {
    $ext = pathinfo($path, PATHINFO_EXTENSION);
    return $ext === '' ? [$path, ''] : [substr($path, 0, -strlen($ext)-1), '.'.$ext];
}));
$render = static fn(string $tpl, array $ctx) => $twig->createTemplate($tpl)->render($ctx);
$enabled = static fn(string $condition, array $ctx) => $render('{% if '.$condition.' %}1{% endif %}', $ctx) === '1';

$defaults = $read('cron/defaults/main.yml');
$cron = $read('cron/tasks/main.yml');
$daily = array_values(array_filter($cron, static fn($t) => isset($t['cron']) && str_contains($t['cron']['job'], '/import_data.sh')))[0]['cron'];
foreach ([[$defaults, '20:0'], [['cron_import_hour'=>'22','cron_import_minute'=>'15'], '22:15']] as [$vars, $expect]) {
    check($render($daily['hour'].':'.$daily['minute'], $vars) === $expect, 'Import time');
}
$dashboard = $read('datahub-dashboard/tasks/main.yml');
$refresh = array_filter($dashboard, static fn($t) => str_contains($t['set_fact']['final_cronjobs'] ?? '', 'app:fetch-data'));
check(count($refresh) === 1 && str_contains(json_encode($cron), 'cronjobs + final_cronjobs'), 'Dashboard runs last');

$imagehub = $read('imagehub/tasks/main.yml');
$meemoo = array_values(array_filter($imagehub, static fn($t) => str_contains($t['set_fact']['cronjobs'] ?? '', 'app:generate-meemoo-iiif-manifests')))[0];
foreach ([['https://example.invalid/',false,false],['https://example.invalid/',null,true],['https://imagehub.example.com/meemoo/iiif/2/',true,false]] as [$url,$setting,$expected]) {
    $cfg = ['meemoo_service_url'=>$url];
    if ($setting !== null) $cfg['meemoo_manifests_enabled'] = $setting;
    $ok = true;
    foreach ($meemoo['when'] as $rule) $ok = $ok && $enabled($rule, ['imagehub'=>$cfg]);
    check($ok === $expected, 'Only the optional meemoo command can be suppressed');
}

$main = $read('datahub-pipeline/tasks/main.yml');
foreach ($main as $task) {
    $copy = $task['ansible.builtin.copy'] ?? $task['copy'] ?? [];
    check(($copy['dest'] ?? '') !== '/etc/ssl/datahub-edb.crt', 'The EDB certificate is installed manually');
}
$vocab = array_values(array_filter($main, static fn($t) => ($t['template']['src'] ?? '') === 'vocabularies.sh'))[0];
check(($vocab['become'] ?? false) && $vocab['become_user'] === 'root'
    && $vocab['template']['owner'] === '{{ application_user }}'
    && $vocab['template']['group'] === '{{ application_user }}'
    && $vocab['template']['mode'] === '0755' && $vocab['template']['validate'] === '/bin/bash -n %s',
    'Validate the temporary vocabulary script as root and install it for the application user');

// Render the actual importer section, independently of the exporter and its credentials.
$importer = explode('[Fixer]', file_get_contents("$roles/datahub-pipeline/templates/datahub.ini"), 2)[0];
foreach ([[], ['username'=>'', 'password'=>''], ['username'=>'fixture', 'password'=>'dummy']] as $auth) {
    $source = ['url'=>'https://adapter.invalid/oai', 'set'=>'vkc', 'local_certificate'=>true] + $auth;
    $ini = $render($importer, ['datahub_pipeline'=>['dir'=>'/example', 'eiz'=>$source]]);
    $cfg = parse_ini_string($ini, true, INI_SCANNER_RAW)['plugin_importer_EIZ'];
    check($cfg['endpoint'] === $source['url'] && $cfg['set'] === 'vkc'
        && $cfg['username'] === ($auth['username'] ?? '') && $cfg['password'] === ($auth['password'] ?? ''),
        'EDB import with optional HTTP authentication');
}

$job = $read('datahub-pipeline/tasks/schedule_import.yml')[0];
check(!$enabled($job['when'], ['datahub_pipeline'=>['ini_configs'=>['example'=>[]]]]), 'No default job for named INIs');
$shared = taskWith($main, 'stage_input');
$local = taskWith($job['block'], 'stage_export');
$first = end($main)['vars']['before_imagehub'];
$guard = taskWith($imagehub, 'require_imagehub')['vars']['require_imagehub'];
$cases = 0;
foreach ([false, true] as $tls) foreach ([false, true] as $verbose) foreach (['','/example/output.txt','/example/log file.txt 2>&1'] as $log) {
    foreach (['single','first','second'] as $phase) {
        $p = [
            'dir'=>'/example', 'output_file'=>$log, 'output_verbose'=>$verbose,
            'rerun'=>$phase !== 'single', 'eiz'=>['local_certificate'=>$tls],
        ];
        $ctx = ['application_user_homedir'=>'/home/test', 'datahub_pipeline'=>$p, 'group_names'=>['imagehub']];
        if ($phase !== 'second') $ctx['before_imagehub'] = $render($first, $ctx) === '1';
        foreach ($job['vars'] as $key=>$tpl) $ctx[$key] = $render($tpl, $ctx);
        $cmd = $ctx['harvest_command'];
        check(str_ends_with($cmd, ' || exit $?'), 'Do not continue on a failed harvest');
        check(str_contains($cmd, 'PERL_LWP_SSL_CA_FILE=/etc/ssl/datahub-edb.crt ') === $tls, 'EDB certificate');
        check(str_contains($cmd, 'PERL_LWP_SSL_VERIFY_HOSTNAME=1 ') === $tls, 'EDB hostname verification');
        check(str_contains($cmd, 'PERL5LIB=/home/test/perl5/lib/perl5/ '), 'Perl path');
        check(str_contains($cmd, '/home/test/perl5/bin/dhconveyor transport -p /example/datahub.ini '.($verbose?'-v ':'').'-L1'), 'Transport command');
        check(str_contains($cmd, 'script -q -e -c ') === ($log !== ''), 'Propagate exit status');
        check(str_contains($cmd, ' /dev/null > ') === ($log !== ''), 'No shared typescript file');
        check(str_contains($cmd, '-before-imagehub.txt') === ($phase === 'first' && $log !== ''), 'Separate first log');
        check(substr_count($cmd, '2>&1') === ($log === '' ? 0 : 1), 'Log stderr once');
        if (str_contains($log, 'log file') && $phase !== 'first') check(str_contains($cmd, "> '/example/log file.txt' 2>&1"), 'Quoted log path');
        $ctx['item'] = ['key'=>'import.test.sqlite','value'=>'/test/data.sqlite'];
        check(!str_contains($render($shared['vars']['stage_input'], $ctx),'--initial'), 'Required shared files');
        check(str_contains($render($local['vars']['stage_export'], $ctx),'--initial') === ($phase === 'first'), 'Initial bootstrap only');
        check($render($guard,$ctx) === ($p['rerun'] ? ' || exit $?' : ''), 'Require ImageHub before a second pass');
        $cases++;
    }
}
echo "PASS: $cases harvest variants, timing, dashboard, meemoo and named INIs.\n";
