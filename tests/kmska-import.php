<?php
declare(strict_types=1);

// Offline rendering only. No inventory, installed application, database or API.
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

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$roles = dirname(__DIR__) . '/roles';
$twig = new Environment(new ArrayLoader(), ['strict_variables' => true, 'autoescape' => false]);
$twig->addFilter(new TwigFilter('quote', static fn (string $value) => $value)); // Simple fixture paths.
$tasks = Yaml::parse(file_get_contents("$roles/imagehub/tasks/main.yml"));
$task = array_values(array_filter($tasks, static fn ($t) => isset($t['vars']['imagehub_manifest_job'])))[0];
$pipeline = ['dir' => '/fixture/pipeline', 'import_script' => 'kmska_import.sh'];
$imagehub = ['dir' => '/fixture/imagehub', 'import_memory_limit' => '1024M'];
$console = $twig->createTemplate($task['vars']['imagehub_console'])->render(['imagehub' => $imagehub]);
$manifest = $twig->createTemplate($task['vars']['imagehub_manifest_job']);
$generate = "$console app:generate-iiif-manifests";
$import = '/fixture/pipeline/kmska_import.sh';

foreach ([[], ['import_script' => 'other.sh'], $pipeline] as $settings) {
    $job = $manifest->render(['imagehub_console' => $console, 'datahub_pipeline' => $settings]);
    $expected = $settings === $pipeline ? "$generate && $import --after-imagehub" : $generate;
    check($job === $expected, 'Only the KMSKA script should rerun on successful manifest generation.');
}
check(str_contains($task['set_fact']['cronjobs'], 'imagehub_manifest_job'), 'Missing manifest job.');
$order = array_flip(array_column(Yaml::parse(file_get_contents(dirname(__DIR__) . '/play.yml')), 'name'));
check(isset($order['Install datahub pipeline'], $order['Install Imagehub'], $order['Install condition reports'])
    && $order['Install datahub pipeline'] < $order['Install Imagehub']
    && $order['Install Imagehub'] < $order['Install condition reports'],
    'ImageHub must run between the initial pipeline and the condition report harvest.');

$profiles = ['kmska', 'vkc', 'anet_br', 'anet_dc', 'anet_hs', 'anet_ph', 'vkc_uat', 'hero_solutions'];
foreach ($profiles as $profile) {
    $pipeline['ini_configs'][$profile] = ['dest' => "$profile.ini"];
}
$script = $twig->createTemplate(file_get_contents("$roles/datahub-pipeline/templates/kmska_import.sh"))->render([
    'datahub_pipeline' => $pipeline, 'imagehub' => $imagehub, 'datahub' => ['dir' => '/fixture/datahub'],
    'application_user_homedir' => '/fixture/home',
]);
check(substr_count($script, '--after-imagehub)') === 1, 'Expected one second pass.');
[$before, $after] = explode('--after-imagehub)', $script);
preg_match_all('/\b([a-z_]+)\.ini\b/', $before, $initial);
preg_match_all('/\b([a-z_]+)\.ini\b/', $after, $final);
check($initial[1] === ['kmska'], 'Only the KMSKA Datahub should run before ImageHub.');
check($final[1] === $profiles, 'Run KMSKA again, then each other profile exactly once.');
check(str_contains($before, 'export KMSKA_REUSE_TEMP_TABLES=0')
    && str_contains($after, 'export KMSKA_REUSE_TEMP_TABLES=1')
    && str_contains($before, 'tms_import.*.sqlite') && !str_contains($after, 'tms_import.*.sqlite'),
    'Only the initial import should clear and rebuild the TMS tables.');
check(str_contains($script, 'copy_export import.iiif_manifests.sqlite')
    && str_contains($script, 'copy_export new_import.transcriptions.sqlite')
    && str_contains(strstr($after, 'run_import kmska.ini', true), "copy_exports '-after-imagehub' ||"),
    'Refresh both ImageHub exports before starting the second import.');
$module = file_get_contents("$roles/datahub-pipeline/files/KMSKA.pm");
check(str_contains($module, 'if ($self->generate_temp_tables && !$ENV{KMSKA_REUSE_TEMP_TABLES})'),
    'The Perl importer must skip table generation on the second pass.');

echo "PASS: KMSKA twice, other profiles once after ImageHub, TMS tables reused.\n";
