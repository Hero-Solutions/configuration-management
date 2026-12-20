<?php
declare(strict_types=1);

// Offline template checks. No inventory, application bootstrap or network.
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigTest;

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
$twig->addTest(new TwigTest('match', static fn(string $value, string $pattern) => preg_match('~'.$pattern.'~D', $value) === 1));
$twig->addFilter(new TwigFilter('bool', static fn($value) => filter_var($value, FILTER_VALIDATE_BOOLEAN)));
$twig->addFilter(new TwigFilter('length', static fn($value) => is_string($value) ? strlen($value) : count($value)));
$twig->addFilter(new TwigFilter('quote', static fn($s) => preg_match('~^[a-zA-Z0-9_@%+=:,./-]+$~D', $s) ? $s : "'".str_replace("'", "'\"'\"'", $s)."'"));
$twig->addFilter(new TwigFilter('regex_replace', static fn($s, $pattern, $to) => preg_replace("~$pattern~", $to, $s)));
$twig->addFilter(new TwigFilter('splitext', static function ($path) {
    $ext = pathinfo($path, PATHINFO_EXTENSION);
    return $ext === '' ? [$path, ''] : [substr($path, 0, -strlen($ext)-1), '.'.$ext];
}));
$twig->addFilter(new TwigFilter('dict2items', static function ($values) {
    $items = [];
    foreach ($values as $key => $value) $items[] = compact('key', 'value');
    return $items;
}));
$twig->addFilter(new TwigFilter('list', 'array_values'));
$twig->addFilter(new TwigFilter('to_json', static fn($value) => json_encode($value, JSON_THROW_ON_ERROR)));
$twig->addFilter(new TwigFilter('selectattr', static fn($rows, $key, $op, $value = null) =>
    array_filter($rows, static function ($row) use ($key, $op, $value) {
        foreach (explode('.', $key) as $part) $row = $row[$part] ?? null;
        return $op === 'defined' ? $row !== null : $op === 'equalto' && $row === $value;
    })));
$twig->addFilter(new TwigFilter('map', static function ($rows, $attribute) {
    foreach (explode('.', $attribute) as $key) $rows = array_column($rows, $key);
    return $rows;
}));
$twig->addFilter(new TwigFilter('flatten', static fn($rows) => $rows));
$render = static fn(string $tpl, array $ctx) => $twig->createTemplate($tpl)->render($ctx);
$enabled = static fn(string $condition, array $ctx) => $render('{% if '.$condition.' %}1{% endif %}', $ctx) === '1';

// A second deployment must not unlink a live Symfony cache or log.
[$move, $link] = $read('common/tasks/link_symfony_folders.yml');
foreach (['datahub','datahub-dashboard','imagehub'] as $role) {
    $tasks = $read("$role/tasks/main.yml");
    $call = taskWith($tasks, 'symfony_repo_dir');
    check($call['include_role'] === ['name'=>'common', 'tasks_from'=>'link_symfony_folders.yml'], 'Shared folders for '.$role);
    $ctx = [str_replace('-', '_', $role)=>['repo_dir'=>'/example/path with spaces']];
    $repo = $render($call['vars']['symfony_repo_dir'], $ctx);
    foreach ($tasks as $task) {
        $file = $task['file'] ?? $task['ansible.builtin.file'] ?? [];
        if (($file['state'] ?? '') !== 'absent') continue;
        foreach ($task['with_items'] ?? $task['loop'] ?? [''] as $item) {
            if (!is_string($item) || !str_contains($file['path'], '/repo/')) continue;
            $path = str_replace('{{ item }}', $item, $file['path']);
            check(!preg_match('~/repo/var/(cache|log)/?$~', $path), 'No cache/log deletion in '.$role);
        }
    }
    foreach (['cache','log'] as $dir) {
        $ctx = ['symfony_repo_dir'=>$repo, 'item'=>$dir];
        $shell = $render($move['ansible.builtin.shell'], $ctx);
        $attrs = $link['ansible.builtin.file'];
        check($render($move['args']['chdir'], $ctx) === "$repo/repo/var" &&
            str_contains($shell, "target='$repo/shared/$dir'") &&
            $render($attrs['dest'], $ctx) === "$repo/repo/var/$dir" &&
            $render($attrs['src'], $ctx) === "$repo/shared/$dir", 'Consistent link paths for '.$role);
        check(str_contains($shell, 'if [ -L "$name" ]; then exit 0; fi')
            && str_contains($shell, 'ln -sT -- "$target" "$name"')
            && str_contains($shell, 'mv -T -- "$name" "$saved"')
            && str_contains($shell, 'mv -nT -- "$saved" "$name"')
            && !str_contains($shell, 'rm ') && !$attrs['follow'], 'Preserve existing paths and never overwrite on rollback');
    }
}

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
$tasksByName = array_column($main, null, 'name');
$allows = static function (array $task, array $ctx) use ($enabled): bool {
    foreach ((array) ($task['when'] ?? []) as $condition) {
        if (!$enabled($condition, $ctx)) return true;
    }
    foreach ($task['assert']['that'] as $condition) {
        if (!$enabled($condition, $ctx)) return false;
    }
    return true;
};
$endpoint = $tasksByName['Require an explicit OAI endpoint for single and named harvests'];
check($main[0] === $endpoint, 'Validate the endpoint before changing the pipeline.');
foreach ([[], ['harvests'=>['muzee'=>['set'=>'muzee']]]] as $options) {
    foreach ([[], ['url'=>''], ['url'=>'   '], ['url'=>'/oai'], ['url'=>'https://']] as $invalid) {
        check(!$allows($endpoint, ['datahub_pipeline'=>$options + ['eiz'=>$invalid]]), 'Missing or invalid OAI endpoint accepted.');
    }
    check($allows($endpoint, ['datahub_pipeline'=>$options + ['eiz'=>['url'=>'https://museums.invalid:8443/oai']]]), 'Explicit OAI endpoint rejected.');
}
check($allows($endpoint, ['datahub_pipeline'=>['ini_configs'=>['museum'=>[]]]]), 'Custom INIs must not require an EDB endpoint.');
$login = $tasksByName['Require HTTPS and a complete login for authenticated OAI harvests'];
foreach ([
    ['https', 'hero', 'fake-hero', true],
    ['http', 'hero', 'fake-hero', false],
    ['https', '', 'fake-hero', false],
    ['https', 'hero', '', false],
    ['https', '', '', true],
] as [$scheme, $username, $password, $expected]) {
    $ctx = ['datahub_pipeline'=>['eiz'=>['url'=>$scheme.'://adapter.invalid/oai','username'=>$username,'password'=>$password]]];
    check($allows($login, $ctx) === $expected, 'Authentication must be complete and restricted to HTTPS.');
}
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
check(!$enabled($job['when'], ['datahub_pipeline'=>['ini_configs'=>[]]]), 'No default job for custom INIs');
$harvestTasks = $read('datahub-pipeline/tasks/harvest.yml');
$deploy = $harvestTasks[0];
$command = taskWith($harvestTasks, 'harvest_command')['vars'];
$loop = taskWith($job['block'], 'ini_path');
$local = taskWith($job['block'], 'allow_initial_export')['vars'];
$stageTask = $read('datahub-pipeline/tasks/stage_sqlite.yml')[0];
$stage = $stageTask['vars']['stage_input'];
$first = end($main)['vars']['before_imagehub'];
$guard = taskWith($imagehub, 'require_imagehub')['vars']['require_imagehub'];
$refreshTables = taskWith($imagehub, 'allow_initial_export');
check($refreshTables['include_role'] === ['name'=>'datahub-pipeline','tasks_from'=>'stage_sqlite.yml']
    && $refreshTables['vars']['allow_initial_export'] === false
    && array_search($refreshTables, $imagehub, true) > array_search(taskWith($imagehub, 'require_imagehub'), $imagehub, true),
    'After ImageHub require the real tables, even without a second harvest');
$refreshAfterImageHub = static function (array $ctx) use ($enabled, $refreshTables): bool {
    foreach ($refreshTables['when'] as $condition) {
        if (!$enabled($condition, $ctx)) return false;
    }
    return true;
};
check($loop['loop_control']['loop_var'] === 'harvest' && $loop['include_tasks'] === 'harvest.yml', 'Independent loop for each INI');
check($deploy['no_log'] && !$deploy['diff'] && $deploy['template']['src'] === 'datahub.ini', 'Do not log the deployed INI');
check($render($deploy['template']['mode'], ['datahub_pipeline'=>[]]) === '0600', 'Single and named INIs must be private by default.');
check($enabled($deploy['when'], end($main)['vars']) && !$enabled($deploy['when'], []), 'Only deploy INIs on the first pass');
check($job['block'][0]['include_tasks'] === 'stage_sqlite.yml' && $harvestTasks[1]['include_tasks'] === 'stage_sqlite.yml',
    'Stage ImageHub inputs once per pass and museum inputs before each harvest');

$items = static fn(string $tpl, array $ctx) => json_decode($render(substr($tpl, 0, -2).' | json_encode }}', $ctx), true, 512, JSON_THROW_ON_ERROR);
$prepare = static function (array $ctx, array $harvest, int $index = 0) use ($render, $loop, $command) {
    $ctx['harvest'] = $harvest;
    $ctx[$loop['loop_control']['index_var']] = $index;
    $ctx['ini_path'] = $render($loop['vars']['ini_path'], $ctx);
    foreach ($command as $key => $tpl) $ctx[$key] = $render($tpl, $ctx);
    return $ctx;
};
$cases = 0;
foreach ([false, true] as $tls) foreach ([false, true] as $verbose) foreach (['','/example/output.txt','/example/log file.txt 2>&1'] as $log) {
    foreach (['single','first','second'] as $phase) {
        $p = [
            'dir'=>'/example', 'output_file'=>$log, 'output_verbose'=>$verbose,
            'rerun'=>$phase !== 'single', 'eiz'=>['local_certificate'=>$tls],
        ];
        $ctx = ['application_user_homedir'=>'/home/test', 'datahub_pipeline'=>$p, 'group_names'=>['imagehub']];
        if ($phase !== 'second') $ctx['before_imagehub'] = $render($first, $ctx) === '1';
        $entries = $items($loop['loop'], $ctx);
        check(count($entries) === 1 && $entries[0]['key'] === '', 'Single default INI');
        $ctx = $prepare($ctx, $entries[0]);
        $cmd = $ctx['harvest_command'];
        check(str_ends_with($cmd, ' || exit $?'), 'Do not continue on a failed harvest');
        check(str_contains($cmd, 'PERL_LWP_SSL_CA_FILE=/etc/ssl/datahub-edb.crt ') === $tls, 'EDB certificate');
        check(str_contains($cmd, 'PERL_LWP_SSL_VERIFY_HOSTNAME=1 ') === $tls, 'EDB hostname verification');
        check(str_contains($cmd, 'PERL5LIB=/home/test/perl5/lib/perl5/ '), 'Perl path');
        check(str_contains($cmd, '/home/test/perl5/bin/dhconveyor transport -p /example/datahub.ini '.($verbose?'-v ':'').'-L1'), 'Transport command');
        check(str_contains($cmd, 'script -q -e -c ') === ($log !== ''), 'Propagate exit status');
        check(str_contains($cmd, ' /dev/null > ') === ($log !== ''), 'No shared typescript file');
        check(!str_contains($cmd, '===') && !str_contains($cmd, '>>'), 'Single VKC import keeps its original log format');
        check(str_contains($cmd, '-before-imagehub.txt') === ($phase === 'first' && $log !== ''), 'Separate first log');
        check(substr_count($cmd, '2>&1') === ($log === '' ? 0 : 1), 'Log stderr once');
        if (str_contains($log, 'log file') && $phase !== 'first') check(str_contains($cmd, "> '/example/log file.txt' 2>&1"), 'Quoted log path');
        $ctx['item'] = ['key'=>'import.test.sqlite','value'=>'/test/data.sqlite'];
        check(!str_contains($render($stage, $ctx),'--initial'), 'Required shared files');
        $ctx['allow_initial_export'] = $render($local['allow_initial_export'], $ctx) === '1';
        check(str_contains($render($stage, $ctx),'--initial') === ($phase === 'first'), 'Initial bootstrap only');
        check($render($guard,$ctx) === ($p['rerun'] ? ' || exit $?' : ''), 'Require ImageHub before a second pass');
        check(!$refreshAfterImageHub($ctx), 'No extra staging for standard imports');
        $cases++;
    }
}

// Render the same INI, SQLite staging and transport templates for the three museums.
$iniTemplate = file_get_contents("$roles/datahub-pipeline/templates/datahub.ini");
$institutions = [
    ['shorthand'=>'MSK', 'name'=>'Museum voor Schone Kunsten Gent'],
    ['shorthand'=>'MUZEE', 'name'=>'Mu.ZEE, Kunstmuseum aan zee'],
    ['shorthand'=>'BRUGGE', 'name'=>'Musea Brugge'],
];
$base = [
    'dir'=>'/example', 'datahub_url'=>'https://hub.invalid', 'institutions'=>$institutions,
    'output_file'=>'/example/output.txt', 'output_verbose'=>true, 'rerun'=>false,
    'condition_path'=>'_metadata.institution\\\\.name.name',
    'eiz'=>['url'=>'https://adapter.invalid/oai','set'=>'vkc','local_certificate'=>true],
];
$fixture = [
    'application_user_homedir'=>'/home/test', 'before_imagehub'=>true, 'datahub_pipeline'=>$base,
    'datahub_pipeline_fix_file_paths'=>['MSK'=>'/msk.fix','MUZEE'=>'/muzee.fix','BRUGGE'=>'/brugge.fix'],
    'datahub'=>['oauth'=>['client_id'=>'test','secret'=>'dummy'],'consumer'=>['username'=>'test','password'=>'dummy']],
];
$defaultIni = $render($iniTemplate, $fixture + ['harvest'=>['key'=>'','value'=>[]]]);
check(str_contains($defaultIni, 'fixers = MSK, MUZEE, BRUGGE') && str_contains($defaultIni, "file_name = '/brugge.fix'"),
    'Default INI keeps all fixers and configured paths');

$profiles = [
    'mskgent'=>['MSK','mskObj','datahub.mskgent.be.fix','import.iiif_manifests.sqlite'],
    'muzee'=>['MUZEE','muzee','datahub.muzee.be.fix','import.iiif_manifests.sqlite'],
    'musea_brugge'=>['BRUGGE','musea_brugge','datahub.museabrugge.be.fix','import.iiif_manifests_musea_brugge.sqlite'],
];
foreach ($profiles as $name => [$institution,$set,$fix,$target]) {
    $fixture['datahub_pipeline']['harvests'][$name] = [
        'set'=>$set, 'institution'=>$institution, 'fix_file'=>$fix,
        'condition_path'=>$name === 'mskgent' ? $base['condition_path'] : '_metadata.institution\\\\.name',
        'sqlite_files'=>[$target=>"https://$name.invalid/manifest.sqlite"],
    ];
}
// A named harvest must not depend on a global set being present.
unset($fixture['datahub_pipeline']['eiz']['set']);
$fixture['datahub_pipeline']['eiz']['username'] = 'hero';
$fixture['datahub_pipeline']['eiz']['password'] = 'fake-hero';
$entries = $items($loop['loop'], $fixture);
$statusJob = taskWith($job['block'], 'publication_command');
$private = array_values(array_filter($main, static fn($task) => ($task['template']['src'] ?? '') === 'publication-check.json.j2'))[0];
check($private['template']['mode'] === '0600' && $private['no_log'] && !$private['diff'], 'Private publication credentials.');
check(end($job['block']) === $statusJob && !$enabled($statusJob['when'], $fixture), 'Check must be opt-in and follow every harvest.');
$checkConfig = file_get_contents("$roles/datahub-pipeline/templates/publication-check.json.j2");
$selection = $tasksByName['Require explicit institutions for publication checks'];
$matching = $tasksByName['Match each managed institution to a single EDB harvest'];
check($allows($selection, $fixture), 'Harvest-only inventories do not need EDB publication mappings.');
foreach ([false, true] as $named) {
    $ctx = $fixture;
    $ctx['datahub']['dir'] = '/data/brugge/datahub';
    $pipeline = &$ctx['datahub_pipeline'];
    $pipeline['publication_check'] = 'report';
    if (!$named) {
        unset($pipeline['harvests']);
        $pipeline['eiz']['set'] = 'vkc';
    }
    check(!$allows($selection, $ctx), 'Publication checks require at least one institution with edb settings.');
    foreach (array_values($profiles) as $i => [$code,$set]) {
        $pipeline['institutions'][$i]['edb'] = ['set'=>$set, 'id_prefix'=>"oai:hub.invalid:$code.invalid:"];
        $item = $pipeline['institutions'][$i];
        check($allows($matching, $ctx + ['item'=>$item]), 'Correct museum/harvest mapping rejected.');
        unset($item['edb']['id_prefix']);
        check(!$allows($matching, $ctx + ['item'=>$item]), 'Missing museum prefix accepted.');
    }
    check($allows($selection, $ctx), 'Explicit museum list rejected.');
    if ($named) {
        $item = $pipeline['institutions'][0];
        $item['edb']['set'] = 'muzee';
        check(!$allows($matching, $ctx + ['item'=>$item]), 'Museum assigned to another harvest.');
    }
    $pipeline['institutions'][] = ['name'=>'KMSKA', 'shorthand'=>'KMSKA'];
    $json = json_decode($render($checkConfig, $ctx), true, flags:JSON_THROW_ON_ERROR);
    check($json['endpoint'] === 'https://adapter.invalid/api/v1/publication-status'
        && $json['username'] === 'hero' && $json['password'] === 'fake-hero'
        && $json['ca_file'] === '/etc/ssl/datahub-edb.crt', 'Reuse HTTPS, certificate and OAI credentials.');
    check(array_column($json['sources'], 'set') === ($named ? ['mskObj','muzee','musea_brugge'] : ['vkc','vkc','vkc'])
        && !str_contains(json_encode($json), 'KMSKA'), 'Only selected institutions on the right hub.');
    $pipeline['rerun'] = true;
    $ctx['before_imagehub'] = true;
    check(!$enabled($statusJob['when'], $ctx), 'Never schedule deletion on the first of two passes.');
    $pipeline['rerun'] = false;
    check($enabled($statusJob['when'], $ctx), 'Single pass must check once.');
    $pipeline['rerun'] = true;
    unset($ctx['before_imagehub']);
    check($enabled($statusJob['when'], $ctx), 'Check after the final pass.');
    $report = $render($statusJob['vars']['publication_command'], $ctx);
    check(str_contains($report, 'php /data/brugge/datahub/bin/console app:delete-unpublished-records')
        && !str_contains($report, '--execute') && !str_contains($report, 'fake-hero'), 'Default to a report without command-line credentials.');
    $pipeline['publication_check'] = 'execute';
    check(str_ends_with($render($statusJob['vars']['publication_command'], $ctx), '--execute || exit $?'), 'Require explicit execution.');
    unset($pipeline);
}
echo "PASS: optional EDB check after the final harvest, protected configuration, VKC and shared hosts, KMSKA excluded.\n";
check(array_column($entries, 'key') === array_keys($profiles), 'Three ordered harvests without a fourth default');
check($render($local['allow_initial_export'], $fixture) === '1', 'Allow the first local ImageHub export on a shared hub');
check(!$refreshAfterImageHub($fixture), 'Named imports without local ImageHub inputs need no refresh');
$fixture['datahub_pipeline']['imagehub_sqlite_files'] = ['import.datahub_record_ids.sqlite'=>'/example/public/ids.sqlite'];
check($refreshAfterImageHub($fixture) && $render($guard, $fixture) === ' || exit $?', 'Require ImageHub and refresh its ID table on Hero');
$tables = $items($refreshTables['vars']['sqlite_inputs'], $fixture);
$idTable = $items($stageTask['loop'], ['sqlite_inputs'=>$tables])[0];
$refreshCmd = $render($stage, $fixture + $refreshTables['vars'] + ['item'=>$idTable]);
check($refreshCmd === '/example/prepare-sqlite.sh /example/public/ids.sqlite import.datahub_record_ids.sqlite || exit $?',
    'The final refresh must not accept a fallback copy');
check($render($stage, $fixture + ['item'=>$idTable, 'allow_initial_export'=>true]) ===
    '/example/prepare-sqlite.sh /example/public/ids.sqlite import.datahub_record_ids.sqlite --initial || exit $?',
    'The same ID table can recover before ImageHub runs');
foreach ($entries as $index => $entry) {
    $name = $entry['key'];
    [$code,$set,$fix,$target] = $profiles[$name];
    $ctx = $prepare($fixture, $entry, $index);
    $ini = $render($iniTemplate, $ctx);
    $file = "/example/datahub_$name.ini";
    check(str_contains($ini, 'username = "hero"') && str_contains($ini, 'password = "fake-hero"')
        && !str_contains($ctx['harvest_command'], 'fake-hero'), "Keep the Hero login in its private INI for $name");
    check($render($deploy['template']['dest'], $ctx) === $file, 'Deploy the same INI that the cron job reads');
    check(str_contains($ini, 'endpoint = "https://adapter.invalid/oai"') && str_contains($ini, 'datahub_url = https://hub.invalid')
        && str_contains($ini, 'set = "'.$set.'"') && str_contains($ini, 'condition_path = "'.$entry['value']['condition_path'].'"'),
        "EDB profile $name");
    check(substr_count($ini, 'file_name = ') === 1 && str_contains($ini, "file_name = '/example/fixes/$fix'")
        && str_contains($ini, "fixers = $code") && str_contains($ini, "condition = '".$institutions[$index]['name']."'"),
        "Only the matching museum fixer for $name");
    $inputs = $items($harvestTasks[1]['vars']['sqlite_inputs'], $ctx);
    check(count($inputs) === 1 && $render($stage, $ctx + ['item'=>['key'=>$target,'value'=>$inputs[$target]]]) ===
        "/example/prepare-sqlite.sh https://$name.invalid/manifest.sqlite $target || exit $?", "Required input for $name");
    $cmd = $ctx['harvest_command'];
    $redirect = $index === 0 ? '>' : '>>';
    check(str_contains($cmd, "transport -p $file -v -L1") && str_contains($cmd, 'PERL_LWP_SSL_CA_FILE=/etc/ssl/datahub-edb.crt')
        && str_contains($cmd, "=== $name | %F %T ===")
        && str_ends_with($cmd, " $redirect /example/output.txt 2>&1 || exit $?"), "Timestamp and shared log for $name");
    $noLog = $ctx;
    $noLog['datahub_pipeline']['output_file'] = '';
    $direct = $prepare($noLog, $entry, $index)['harvest_command'];
    check(!str_contains($direct, '===') && !str_contains($direct, '>') && str_ends_with($direct, "$file -v -L1 || exit $?"),
        "Direct transport without a log for $name");
    $ctx['datahub_pipeline']['rerun'] = true;
    check(!$refreshAfterImageHub($ctx), 'A second harvest already stages the required tables');
    $ctx['datahub_pipeline']['output_file'] = '/example/log file.txt 2>&1';
    check(str_ends_with($prepare($ctx, $entry, $index)['harvest_command'], " $redirect '/example/log file-before-imagehub.txt' 2>&1 || exit $?"),
        'Separate first-pass log shared by all museums');
    $ctx['before_imagehub'] = false;
    check(str_ends_with($prepare($ctx, $entry, $index)['harvest_command'], " $redirect '/example/log file.txt' 2>&1 || exit $?")
        && !$render($local['allow_initial_export'], $ctx), 'Final pass uses the configured log and requires the new ImageHub export');
}
echo "PASS: shared Symfony links, $cases standard variants, three generated INIs, TLS, per-harvest SQLite, one log per pass, ImageHub and dashboard.\n";
