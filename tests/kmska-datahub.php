<?php
declare(strict_types=1);

// Offline only. No inventory, application bootstrap, real database or nginx.
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

$vendor = dirname(__DIR__, 2) . '/iiif-condition-reports/vendor';
require $vendor . '/composer/ClassLoader.php';
$loader = new Composer\Autoload\ClassLoader();
$loader->addPsr4('Symfony\\Component\\Yaml\\', $vendor . '/symfony/yaml');
$loader->addPsr4('Twig\\', $vendor . '/twig/twig/src');
$loader->register();

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function readYaml(string $file): array
{
    return Yaml::parse(file_get_contents($file));
}

function runScript(string $file): string
{
    ob_start();
    try {
        require $file;
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

$project = dirname(__DIR__);
$role = "$project/roles/datahub";
$main = readYaml("$role/tasks/main.yml");
$twig = new Environment(new ArrayLoader(), ['strict_variables' => true, 'autoescape' => false]);
$twig->addFilter(new Twig\TwigFilter('bool', static fn ($value) => filter_var($value, FILTER_VALIDATE_BOOL)));

function condition(string $expression, array $vars): bool
{
    global $twig;
    return $twig->createTemplate('{% if ' . $expression . ' %}yes{% endif %}')->render($vars) === 'yes';
}

$plays = array_column(readYaml("$project/play.yml"), null, 'name');
check(in_array('tmssync', explode(',', $plays['Install mariadb']['hosts']), true), 'TMS needs MariaDB.');

$aclTasks = array_filter($main, static fn ($task) => isset($task['ansible.posix.acl']));
$composer = array_search('Install datahub through composer', array_column($main, 'name'), true);
check(count($aclTasks) === 1 && array_key_first($aclTasks) < $composer,
    'Repair Symfony permissions before Composer clears the cache.');
$acl = reset($aclTasks);
check($acl['with_nested'] === [['cache', 'log'], ['{{ application_user }}', '{{ php.user }}'], [false, true]]
    && $acl['ansible.posix.acl']['recursive'] && $acl['ansible.posix.acl']['permissions'] === 'rwX',
    'Both users need access to existing and newly created cache and log files.');

$include = array_values(array_filter($main, static fn ($task) =>
    ($task['include_tasks']['file'] ?? '') === 'extra_scripts.yml'))[0];
$repoTask = array_values(array_filter($main, static fn ($task) => $task['name'] === 'Create repo folder'))[0];
$recursive = $twig->createTemplate($repoTask['file']['recurse']);
foreach (['datahub.kmska.be', 'temporary.invalid', 'datahub.mskgent.be'] as $domain) {
    foreach (['', 'kmska', 'another_directory'] as $selection) {
        $vars = ['datahub' => ['nginx' => ['server_name' => $domain]]];
        if ($selection !== '') {
            $vars['datahub']['extra_scripts'] = $selection;
        }
        check(condition($include['when'], $vars) === ($selection !== ''), 'Scripts must depend only on host_vars.');
        check((bool) $recursive->render($vars) === ($selection === ''), 'Unexpected recursive ownership.');
    }
}
check(!condition($include['when'], []), 'Extra scripts must be opt-in.');
check($include['include_tasks']['apply']['tags'] === ['datahub_extra_scripts'], 'Missing scripts tag.');
$tasks = readYaml("$role/tasks/" . $include['include_tasks']['file']);
$bundleDir = "$role/files/kmska";
$bundle = readYaml("$bundleDir/scripts.yml");
check($bundle['json_exports'] === ['rooms.json', 'osctexts.json'], 'Wrong backup list.');
$blocks = array_merge(...array_column($tasks, 'block'));
$repair = array_values(array_filter($blocks, static fn ($task) => ($task['file']['state'] ?? '') === 'file'))[0];
check($repair['file']['owner'] === '{{ application_user }}' && $repair['file']['group'] === '{{ php.group }}'
    && $repair['file']['mode'] === '0640', 'Only the nightly job should write the exports.');
foreach ([[], ['isreg' => false], ['isreg' => true]] as $stat) {
    check(condition($repair['when'], ['item' => ['stat' => $stat]]) === ($stat['isreg'] ?? false),
        'Only repair existing regular backups.');
}

// Intervening commands must not change which export result the generators use.
$import = $bundle['nightly_import'];
$jobs = [
    'vocabularies',
    'php /test/bin/console tms:export > /var/log/datahub/tmssync.log 2>&1',
    'cleanup >> /var/log/datahub/tmssync.log 2>&1',
    'php /test/generate_ids_table.php > /var/log/datahub/pids.log 2>&1',
    'php /test/public/generate_rooms.php > /var/log/datahub/rooms.log 2>&1',
    'php /test/public/generate_osctexts.php > /var/log/datahub/osctexts.log 2>&1',
    'next_job',
];
$findJob = static function (string $name) use ($jobs): string {
    $matches = array_filter($jobs, static fn ($job) => str_contains($job, $name));
    check(count($matches) === 1, "Expected one cron job for $name.");
    return reset($matches);
};
$cronTemplate = $twig->createTemplate(file_get_contents("$project/roles/cron/templates/cronjobs.sh"));
$script = $cronTemplate->render([
    'cronjobs' => $jobs,
    'cron_import_command' => $findJob($import['command']),
    'cron_after_import' => array_map($findJob, $import['on_success']),
]);
check(preg_split('/\R+/', trim($script)) === [
    '#!/bin/bash', $jobs[0], $jobs[1], 'import_status=$?', $jobs[2], $jobs[3],
    'if [ "$import_status" = 0 ]; then', '  ' . $jobs[4], 'fi',
    'if [ "$import_status" = 0 ]; then', '  ' . $jobs[5], 'fi', $jobs[6],
], 'Keep the cron order, log destinations and TMS exit status.');
check(preg_split('/\R+/', trim($cronTemplate->render(['cronjobs' => $jobs]))) === ['#!/bin/bash', ...$jobs],
    'Leave cron scripts without an import condition unchanged.');

$cronDefaults = readYaml("$project/roles/cron/defaults/main.yml");
$nginxDefaults = readYaml("$project/roles/nginx/defaults/main.yml");
check($cronDefaults['cron_enabled'] && !$nginxDefaults['nginx_daily_reload'], 'Unexpected defaults for existing servers.');
$cron = readYaml("$project/roles/cron/tasks/main.yml");
$scheduled = array_filter($cron, static fn ($task) => in_array('cron_schedule', $task['tags'] ?? [], true));
check(count($scheduled) === 2, 'Both nightly schedules must be switchable.');
foreach ($scheduled as $task) {
    $disabled = $twig->createTemplate($task['cron']['disabled']);
    check(!(bool) $disabled->render($cronDefaults) && (bool) $disabled->render(['cron_enabled' => false]),
        'Wrong migration schedule.');
}
$nginx = readYaml("$project/roles/nginx/tasks/main.yml");
$reload = array_values(array_filter($nginx, static fn ($task) => isset($task['cron'])))[0]['cron'];
check($reload['user'] === 'root' && $reload['hour'] === '5' && $reload['minute'] === '0'
    && $reload['job'] === '/usr/sbin/nginx -t -q && /usr/bin/systemctl reload nginx'
    && str_contains($reload['state'], 'nginx_daily_reload'), 'Unexpected nginx schedule.');
$vhosts = readYaml("$project/roles/nginx/tasks/create_vhost.yml");
$https = array_merge(...array_column($vhosts, 'block'));
$fileCheck = array_column($https, null, 'register')['certificate_file']['failed_when'];
check(!condition($fileCheck, ['certificate_file' => ['stat' => ['isreg' => true]]])
    && condition($fileCheck, ['certificate_file' => ['stat' => ['exists' => false]]]),
    'Check certificate files before replacing the vhost.');

$source = file_get_contents("$project/roles/nginx/templates/php.vhost");
$template = $twig->createTemplate(str_replace('{% elif ', '{% elseif ', $source));
$site = ['server_name' => 'temporary.invalid', 'name' => 'test', 'document_root' => '/example/public',
    'index' => 'index.php', 'auth_basic' => '',
    'ssl' => ['cert' => '/test/cert.pem', 'key' => '/test/key.pem', 'chain' => '/test/chain.pem']];
$server = ['listen_ports' => ['443'], 'nginx_log_dir' => '/logs', 'php_fpm_socket_dir' => '/run',
    'php_fpm_socket_pattern' => 'test.sock', 'nginx_fastcgi_params_file' => 'fastcgi.conf',
    'php' => ['request_buffering' => 'on', 'temp_path' => 'fastcgi_temp']];
$plain = $template->render(['vhost' => $site] + $server);
check(str_contains($plain, '443 ssl;') && str_contains($plain, 'return 301 https://')
    && !str_contains($plain, 'proxy_pass'), 'Unexpected default PHP vhost.');
// Old host variables must not route images around Apache's access checks.
$site['index'] = $site['directory_index'] = 'imagehub.php';
$site += ['cors' => true, 'reverse_proxy' => 'https://images.invalid/iiif/2/', 'reverse_proxy_filedir' => 'c/iiif/2'];
$imagehubSite = $template->render(['vhost' => $site] + $server);
check(!str_contains($imagehubSite, 'proxy_pass')
    && str_contains($imagehubSite, 'index imagehub.php index.html index.htm;')
    && str_contains($imagehubSite, 'try_files $uri /imagehub.php$is_args$args;')
    && str_contains($imagehubSite, 'add_header Access-Control-Allow-Origin * always;'),
    'Standalone ImageHub must serve PHP with CORS and leave Cantaloupe to Apache.');

$proxyIp = '192.0.2.45';
$http = ['listen_ports' => ['80']] + $server;
$standaloneTasks = readYaml("$project/roles/imagehub/tasks/standalone.yml");
$vhost = end($standaloneTasks)['include_role']['apply']['vars']['nginx_vhost'];
$allowedIp = $twig->createTemplate($vhost['allowed_ip']);
$site['allowed_ip'] = $allowedIp->render(['imagehub' => ['nginx' => []]]);
$open = $template->render(['vhost' => $site] + $http);
check($site['allowed_ip'] === '' && str_contains($open, 'allow all;')
    && !str_contains(strstr($open, 'location ', true), 'deny all;'),
    'A standalone ImageHub without proxy_ip must remain accessible.');
$site['allowed_ip'] = $allowedIp->render(['imagehub' => ['nginx' => ['proxy_ip' => $proxyIp]]]);
foreach (['', 'Login'] as $login) {
    $restricted = $template->render(['vhost' => ['auth_basic' => $login] + $site] + $http);
    check(str_contains(strstr($restricted, 'location ', true), "allow $proxyIp;\n  deny all;")
        && substr_count($restricted, 'allow ') === 1 && !str_contains($restricted, 'satisfy any')
        && !str_contains($restricted, 'return 301') && !str_contains($restricted, 'real_ip_header'),
        'Only the proxy may access ImageHub, including static files and PHP.');
}

$pipeline = readYaml("$project/roles/datahub-pipeline/tasks/main.yml");
$imagehub = readYaml("$project/roles/imagehub/tasks/main.yml");
$schedule = readYaml("$project/roles/datahub-pipeline/tasks/schedule_import.yml")[0];
$script = array_values(array_filter($pipeline, static fn ($task) => ($task['template']['src'] ?? '') === '{{ datahub_pipeline.import_script }}'))[0];
check(($script['become'] ?? false) && $script['become_user'] === 'root'
    && $script['template']['owner'] === '{{ application_user }}' && $script['template']['group'] === '{{ application_user }}'
    && $script['template']['mode'] === '0755' && $script['template']['validate'] === '/bin/bash -n %s'
    && condition($script['when'], ['datahub_pipeline' => ['import_script' => 'kmska_import.sh']])
    && !condition($script['when'], ['datahub_pipeline' => []]),
    'Validate the temporary import script as root and install it for the application user only when configured.');
$ini = array_values(array_filter($pipeline, static fn ($task) => ($task['template']['src'] ?? '') === 'datahub.ini'))[0];
$namedIni = array_values(array_filter($pipeline, static fn ($task) => ($task['template']['src'] ?? '') === '{{ item.value.template }}'))[0];
$iniMode = $twig->createTemplate($namedIni['template']['mode']);
check($namedIni['no_log'] && $namedIni['become_user'] === '{{ application_user }}'
    && $iniMode->render(['datahub_pipeline' => ['ini_mode' => '0600'], 'omit' => 'omit']) === '0600'
    && $iniMode->render(['datahub_pipeline' => [], 'omit' => 'omit']) === 'omit',
    'Keep named INI credentials out of the loop output and only change permissions when requested.');
check(end($pipeline)['include_tasks'] === 'schedule_import.yml'
    && end($imagehub)['include_role']['tasks_from'] === 'schedule_import.yml'
    && end($imagehub)['when'] === 'datahub_pipeline.rerun', 'Both passes must use the same import rule.');
foreach ([false, true] as $multi) {
    $vars = ['datahub_pipeline' => $multi ? ['ini_configs' => ['museum' => ['dest' => 'museum.ini']]] : []];
    check(condition($ini['when'], $vars) === !$multi && condition($schedule['when'], $vars) === !$multi,
        'Schedule the default import exactly when its INI file is generated.');
}
$standalone = array_values(array_filter($imagehub, static fn ($task) => ($task['include_tasks'] ?? '') === 'standalone.yml'))[0];
foreach ([[false, false], [false, true], [true, false], [true, true]] as [$rs, $cantaloupe]) {
    $vars = ['is_resourcespace' => $rs, 'is_cantaloupe' => $cantaloupe];
    check(condition($standalone['when'], $vars) === (!$rs && !$cantaloupe), 'Wrong standalone ImageHub selection.');
}

$profile = $imagehub[0];
check(!condition($profile['when'], ['imagehub' => []])
    && condition($profile['when'], ['imagehub' => ['profile' => 'kmska']])
    && $profile['include_vars']['hash_behaviour'] === 'merge', 'ImageHub profiles must be opt-in and keep host settings.');
$profileFile = $twig->createTemplate($profile['include_vars']['file'])->render(['imagehub' => ['profile' => 'kmska']]);
$kmska = readYaml("$project/roles/imagehub/vars/$profileFile")['imagehub'];

// Render the role template offline. Jinja's default keeps explicit false and empty strings.
$renderer = new Environment(new ArrayLoader(), ['strict_variables' => true, 'autoescape' => false]);
$renderer->addFilter(new Twig\TwigFilter('bool', static fn ($value) => filter_var($value, FILTER_VALIDATE_BOOL)));
$renderer->addFilter(new Twig\TwigFilter('to_json', 'json_encode'));
$renderer->addFilter(new Twig\TwigFilter('combine', static fn ($base, $items) => array_merge($base, ...$items)));
$env = $renderer->createTemplate(file_get_contents("$role/templates/.env"));
$datahub = [
    'app_secret' => 'fixture', 'oauth' => ['passphrase' => 'fixture', 'encryption_key' => 'fixture'],
    'mongodb' => ['host' => 'localhost', 'port' => 27017, 'database' => 'test', 'username' => 'test', 'password' => 'fixture'],
];
$contact = [
    'service_organisation' => 'Museum Test', 'service_organisation_website' => 'https://museum.invalid',
    'service_email' => 'museum@example.invalid', 'contact_email' => 'oai@example.invalid',
];
foreach ([[], $contact, ['oai_default_set' => 'institution:example']] as $settings) {
    $dotenv = $env->render(['datahub' => $settings + $datahub, 'datahub_pipeline' => ['output_file' => '/test/log']]);
    $expected = [
        'SERVICE_ORGANISATION' => $settings['service_organisation'] ?? 'meemoo vzw',
        'SERVICE_ORGANISATION_WEBSITE' => $settings['service_organisation_website'] ?? 'http://www.meemoo.be',
        'SERVICE_ADDRESS' => $settings['service_email'] ?? 'support@meemoo.be',
        'DATAHUB_OAI_CONTACT_EMAIL' => $settings['contact_email'] ?? 'support@meemoo.be',
    ];
    if (isset($settings['oai_default_set'])) {
        $expected['DATAHUB_OAI_DEFAULT_SET'] = $settings['oai_default_set'];
    } else {
        check(!str_contains($dotenv, 'DATAHUB_OAI_DEFAULT_SET='), 'The default OAI set must be opt-in.');
    }
    foreach ($expected as $key => $value) {
        check(str_contains($dotenv, $key . '=' . json_encode($value)), "Wrong Datahub setting for $key.");
    }
}

$source = file_get_contents("$project/roles/imagehub/templates/imagehub.yaml");
$source = preg_replace('/(imagehub\.\w+) \| default\(([^()]*)\)/', '($1 ?? $2)', $source);
$source = str_replace(['{% elif ', '.items()', 'replace("\'", "\'\'")'], ['{% elseif ', '', 'replace({"\'": "\'\'"})'], $source);
$configTemplate = $renderer->createTemplate($source);
$base = [
    'repo_dir' => '/test/imagehub',
    'public' => true, 'adfs_values' => ['Museum'], 'exclude_relations' => ['example'],
    'iiif_versions' => [3], 'manifest_languages' => ['nl'], 'main_iiif_version' => 3,
    'extra_datahub_fields' => [], 'transcription_fields' => [], 'datahub_metadata_fields' => [],
    'store_transcriptions' => 'false', 'store_datahub_metadata' => 'false', 'store_datahub_record_ids' => 'false',
    'one_manifest_per_object' => 'false', 'use_placeholder_for_images_in_copyright' => 'false', 'placeholder_id' => 1,
    'resourcespace_api_url' => 'https://rs.invalid/api/',
];
foreach (explode(' ', 'resourcespace_api_username resourcespace_annotations_url datahub_url related_works_xpath ftp_folder '
    . 'meemoo_service_url meemoo_manifest_label_en meemoo_manifest_label_nl meemoo_canvas_label_en meemoo_canvas_label_nl '
    . 'credit_extra_info_en credit_extra_info_nl credit_suffix_en credit_suffix_nl cantaloupe_url service_url adfs_key '
    . 'authentication_url auth_description auth_label manifest_label_en manifest_label_nl canvas_label_en canvas_label_nl') as $key) {
    $base[$key] = 'fixture';
}
$sso = [
    'enabled' => true, 'tenant_id' => 'example-tenant', 'client_id' => 'example-client',
    'client_secret' => 'test-only-secret', 'role' => 'ImageHub.Access',
];
foreach (['default' => [], 'adfs' => ['public' => false], 'kmska' => $kmska,
          'read_only' => ['resourcespace_read_only' => true] + $kmska,
          'writable' => ['resourcespace_read_only' => false] + $kmska,
          'proxy' => ['nginx' => ['proxy_ip' => $proxyIp]] + $kmska,
          'entra' => ['sso' => $sso] + $kmska] as $name => $settings) {
    $values = $settings + $base;
    foreach ($values as $key => $value) {
        if (is_bool($value) && !in_array($key, ['public', 'sync_keywords', 'include_description', 'resourcespace_read_only', 'require_generateiiifimage'], true)) {
            $values[$key] = $value ? 'true' : 'false';
        }
    }
    $config = Yaml::parse($configTemplate->render(['imagehub' => $values, 'rs_api_key' => 'fixture']));
    $rendered[$name] = $config['parameters'];
    $dates = $rendered[$name]['datahub_data_definition'];
    check(($dates['earliest_date']['field'] ?? null) === 'earliestdate'
        && ($dates['latest_date']['field'] ?? null) === 'latestdate', "Missing artwork date mapping for $name.");
    check(($config['framework'] ?? null) === ($name === 'proxy' ? [
        'trusted_proxies' => [$proxyIp], 'trusted_headers' => ['x-forwarded-proto'],
    ] : null), 'Only trust the configured proxy for the external protocol.');
}
check($rendered['proxy'] === $rendered['kmska'], 'The proxy must not change ImageHub authentication or public URLs.');
$default = $rendered['default'];
$museum = $rendered['kmska'];
$descriptionSet = 'descriptiveMetadata[@xml:lang="{language}"]/objectIdentificationWrap/objectDescriptionWrap/objectDescriptionSet';
check($default['datahub_data_definition']['short_description']['xpath'] === '(' . $descriptionSet . '/descriptiveNoteValue)[1]',
    'Keep the default description mapping for other museums.');
check($museum['datahub_data_definition']['short_description'] === [
    'xpath' => '(' . $descriptionSet . '[@type="note"]/descriptiveNoteValue[@xml:lang="{language}"])[1]',
    'field' => 'description',
], 'KMSKA must only sync a short note in the configured language to ResourceSpace.');
check($default['require_generateiiifimage'] === true && $museum['require_generateiiifimage'] === false,
    'Only the KMSKA profile should bypass the ResourceSpace generateiiifimage check.');
check(!isset($default['resourcespace_read_only']) && !isset($museum['resourcespace_read_only'])
    && $rendered['read_only']['resourcespace_read_only'] === true, 'Read-only access must be opt-in.');
unset($rendered['read_only']['resourcespace_read_only']);
check($rendered['writable'] === $museum && $rendered['read_only'] === $museum,
    'Read-only mode must preserve all other ImageHub settings.');
check($default['public_use']['public_folder'] === 'public%2F' && $default['public_use']['private_folder'] === 'private%2F'
    && isset($default['datahub_data_definition']['keywords'], $default['iiif_metadata_fields']['description'])
    && $default['credit_line']['nl']['sabam_suffix'] === 'België' && $default['credit_line']['en']['sabam_suffix'] === 'Belgium'
    && !$default['store_transcriptions'] && $default['adfs_requirements']['public'], 'Default ImageHub settings changed.');
check($museum['resourcespace_api_url'] === $base['resourcespace_api_url']
    && $museum['adfs_requirements']['public'] && !isset($museum['entra'])
    && $museum['authentication_url'] === 'https://iiif.kmska.be/authenticate', 'Wrong KMSKA access settings.');
check($museum['iiif_versions'] === [2, 3] && (int) $museum['main_iiif_version'] === 3
    && $museum['cantaloupe_url'] === 'https://iiif.kmska.be/c/iiif/2/',
    'KMSKA publishes both manifest versions, exports version 3 and uses Image API 2.');
check(!isset($rendered['adfs']['entra']) && $rendered['adfs']['adfs_requirements'] === [
    'public' => false, 'key' => 'fixture', 'values' => ['Museum'],
], 'Existing ADFS settings changed.');
check($rendered['entra']['env(IMAGEHUB_ENTRA_SECRET_FILE)'] === '/test/imagehub/shared/entra-client-secret'
    && !str_contains(json_encode($rendered['entra']), $sso['client_secret'])
    && !$rendered['entra']['adfs_requirements']['public'] && $rendered['entra']['entra'] === [
    'tenant_id' => $sso['tenant_id'], 'client_id' => $sso['client_id'],
    'client_secret' => '%env(file:IMAGEHUB_ENTRA_SECRET_FILE)%', 'role' => $sso['role'],
], 'Entra must disable public access and keep the secret out of the YAML.');
check($museum['public_use']['public_folder'] === 'public@' && $museum['public_use']['private_folder'] === 'private@'
    && !isset($museum['datahub_data_definition']['keywords']) && $museum['exclude_relations'] === []
    && $museum['datahub_data_definition']['iiif_sort_number']['field'] === 'iiifsortnumber'
    && $museum['credit_line']['nl']['sabam_suffix'] === '' && $museum['credit_line']['en']['sabam_suffix'] === '',
    'Wrong KMSKA image or ResourceSpace settings.');
check($museum['store_transcriptions'] && $museum['store_datahub_metadata']
    && $museum['transcription_fields']['fr'] === 'translation_fr'
    && $museum['iiif_metadata_fields']['transcription_translation']['value']['fr'] === 'translation_fr'
    && !isset($museum['iiif_metadata_fields']['description'])
    && array_keys(array_diff_key($museum['iiif_metadata_fields'], $default['iiif_metadata_fields'])) === [
        'transcription_original', 'transcription_translation', 'interpretation_research_restoration_image', 'image_spectrum', 'image_view_type',
    ], 'Only KMSKA should receive the five extra manifest fields.');

$root = __DIR__ . '/kmska-test-' . bin2hex(random_bytes(8));
$repo = "$root/repo";
$shared = "$root/shared";
$dirs = [$root, $repo, "$repo/public", $shared, "$shared/kmska-json"];
foreach ($dirs as $dir) {
    mkdir($dir, 0700);
}
try {
    foreach ($bundle['files'] as $file) {
        copy("$bundleDir/$file", "$repo/$file");
    }
    $auth = ['username' => 'fixture', 'password_hash' => password_hash('fake-pass', PASSWORD_DEFAULT)];
    $dsn = 'sqlite:' . $shared . '/test.sqlite';
    $config = json_encode([
        'database' => ['dsn' => $dsn, 'username' => '', 'password' => ''],
        'basic_auth' => $auth,
    ], JSON_THROW_ON_ERROR);
    file_put_contents("$shared/kmska.json", $config);
    $db = new PDO($dsn);
    $db->exec(<<<'SQL'
        CREATE TABLE vworkpids (ID INTEGER, workPid TEXT);
        CREATE TABLE vdatapids (ID INTEGER, _id TEXT, dataPid TEXT);
        INSERT INTO vworkpids VALUES (2, 'work'), (3, 'not assigned');
        INSERT INTO vdatapids VALUES (2, 'A & "B"', 'https://example.invalid/data/42'), (3, 'skip', 'unused');
        CREATE TABLE vexhibitiontitles (_id INTEGER, title TEXT);
        CREATE TABLE vexhibitiontexts (_id INTEGER, title TEXT, textTypeID INTEGER, name TEXT, textEntry TEXT);
        CREATE TABLE vexhibitions (exhibitionID INTEGER, objectNumber TEXT);
        INSERT INTO vexhibitiontitles VALUES (17, '1.2. Zaal'), (18, 'Zonder nummer');
        INSERT INTO vexhibitiontexts VALUES (17, '1.2. Zaal', 162, 'Zaal', 'Eén' || char(13,10) || 'Twee');
        INSERT INTO vexhibitiontexts VALUES (19, 'Annexe', 164, 'Annexe', 'Texte');
        INSERT INTO vexhibitions VALUES (17, '001'), (17, 'A/2');
        CREATE TABLE vosctexts (eventName TEXT, languageID INTEGER, textEntry TEXT, textType TEXT);
        INSERT INTO vosctexts VALUES ('Event', 2, 'Nederlands', 'label_ENG'),
            ('Event', NULL, 'Français', 'label_FRE'), ('Event', NULL, 'Other', 'intro');
        SQL);
    runScript("$repo/generate_ids_table.php");
    $csv = file("$repo/public/pids.csv", FILE_IGNORE_NEW_LINES);
    check(count($csv) === 2 && $csv[0] === 'inventarisnummer,pid,url', 'PID filter or header changed.');
    check(str_getcsv($csv[1], ',', '"', '') === ['A & "B"', '42',
        'https://datahub.kmska.be/oai/?verb=GetRecord&metadataPrefix=oai_lido&identifier=oai:datahub.kmska.be:kmska.be:42'], 'Invalid PID CSV.');
    check(str_contains(file_get_contents("$repo/public/pids.html"), 'A &amp; &quot;B&quot;'), 'Unescaped PID HTML.');

    foreach (['rooms', 'osctexts'] as $name) {
        runScript("$repo/public/generate_$name.php");
        $snapshot = "$shared/kmska-json/$name.json";
        check(runScript("$repo/public/$name.php") === file_get_contents($snapshot), "Different $name response.");
    }
    $rooms = json_decode(file_get_contents("$shared/kmska-json/rooms.json"), true, 512, JSON_THROW_ON_ERROR);
    check($rooms === [
        ['id' => '17', 'number' => '1.2.', 'name' => 'Zaal', 'title' => '1.2. Zaal',
            'names' => ['nl' => 'Zaal'], 'texts' => ['nl' => 'Eén\nTwee'], 'objects' => ['001', 'A/2']],
        ['id' => '18', 'title' => 'Zonder nummer'],
        ['id' => '19', 'title' => 'Annexe', 'names' => ['fr' => 'Annexe'], 'texts' => ['fr' => 'Texte']],
    ], 'Room JSON contract changed.');
    $osc = json_decode(file_get_contents("$shared/kmska-json/osctexts.json"), true, 512, JSON_THROW_ON_ERROR);
    check($osc === ['Event' => ['label' => ['nl' => 'Nederlands', 'fr' => 'Français'],
        'intro' => ['default' => 'Other']]], 'OSC language mapping changed.');

    $previous = [];
    foreach (['rooms', 'osctexts'] as $name) {
        $previous[$name] = file_get_contents("$shared/kmska-json/$name.json");
    }
    $checkFallback = static function (string $scenario) use ($repo, $shared, $previous): void {
        foreach ($previous as $name => $json) {
            http_response_code(200);
            check(runScript("$repo/public/$name.php") === $json && http_response_code() === 200,
                "$name did not serve its backup during $scenario.");
            check(file_get_contents("$shared/kmska-json/$name.json") === $json, "$scenario replaced $name.");
        }
    };
    unlink("$shared/kmska.json");
    $checkFallback('missing database configuration');
    file_put_contents("$shared/kmska.json", $config);
    $db->exec("UPDATE vexhibitiontitles SET title = X'FF'; UPDATE vosctexts SET textEntry = X'FF'");
    foreach (['rooms', 'osctexts'] as $name) {
        try {
            runScript("$repo/public/generate_$name.php");
            throw new RuntimeException("Invalid $name export succeeded.");
        } catch (JsonException $error) {
            check($error->getCode() === JSON_ERROR_UTF8, 'Unexpected JSON error.');
        }
    }
    $checkFallback('invalid UTF-8');

    // Expected output from the original KMSKA scripts, including the split without a space.
    $db->exec(<<<'SQL'
        DELETE FROM vexhibitiontitles;
        DELETE FROM vexhibitiontexts;
        DELETE FROM vexhibitions;
        DELETE FROM vosctexts;
        INSERT INTO vexhibitiontitles VALUES (20, '1.2'), (21, '2.3 Zaal' || char(10) || 'A');
        INSERT INTO vexhibitiontexts VALUES (20, 'Other title', 165, NULL, 'English');
        INSERT INTO vosctexts VALUES ('Event', NULL, 'Updated', 'label' || char(10) || 'line_DUT');
        SQL);
    $checkFallback('changed source data before the next scheduled export');
    $rooms = [
        ['id' => '20', 'number' => '', 'name' => '.2', 'title' => '1.2',
            'names' => [], 'texts' => ['en' => 'English']],
        ['id' => '21', 'title' => "2.3 Zaal\nA"],
    ];
    $osc = ['Event' => ["label\nline_DUT" => ['default' => 'Updated']]];
    foreach (['rooms' => $rooms, 'osctexts' => $osc] as $name => $data) {
        runScript("$repo/public/generate_$name.php");
        $expected = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        check(runScript("$repo/public/$name.php") === $expected, "Original $name output changed.");
        check(file_get_contents("$shared/kmska-json/$name.json") === $expected, "Stale $name backup.");
    }

    $db->exec('DELETE FROM vexhibitiontitles; DELETE FROM vexhibitiontexts; DELETE FROM vexhibitions; DELETE FROM vosctexts');
    foreach (['rooms', 'osctexts'] as $name) {
        $snapshot = "$shared/kmska-json/$name.json";
        $previous = file_get_contents($snapshot);
        runScript("$repo/public/generate_$name.php");
        check(file_get_contents($snapshot) === $previous, "Empty nightly export replaced $name.");
        check(runScript("$repo/public/$name.php") === $previous, "Empty request lost the $name backup.");

        unlink($snapshot);
        http_response_code(200);
        check(runScript("$repo/public/$name.php") === '' && http_response_code() === 503 && !is_file($snapshot),
            "Unexpected $name response before the first export.");
    }
    $db = null;
    http_response_code(200);
    $api = "$repo/public/loan_projects.php";
    $_SERVER = ['SCRIPT_FILENAME' => realpath($api), 'REQUEST_METHOD' => 'GET', 'HTTPS' => 'on',
        'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('fixture:fake-pass')];
    $_GET = [];
    $manifest = json_decode(runScript($api), true, 512, JSON_THROW_ON_ERROR);
    check(http_response_code() === 200 && $manifest['schema_version'] === 2, 'Loan API manifest failed.');
    $settings = ['basic_auth' => $auth, 'exhibition_ids' => null, 'document_departments' => []];
    $never = static fn () => throw new RuntimeException('Unexpected connection.');
    check(handleRequest($settings, ['REQUEST_METHOD' => 'GET'], [], $never)['status'] === 400, 'HTTP accepted.');
    unset($_SERVER['HTTP_AUTHORIZATION']);
    check(handleRequest($settings, $_SERVER, [], $never)['status'] === 401, 'Anonymous API request accepted.');
} finally {
    unset($db);
    foreach (array_reverse($dirs) as $dir) {
        foreach (new FilesystemIterator($dir) as $file) {
            if ($file->isFile()) {
                unlink($file->getPathname());
            }
        }
        rmdir($dir);
    }
}
echo "Host settings, ImageHub profiles, schedules, permissions, TLS checks, KMSKA exports and loan API passed.\n";
