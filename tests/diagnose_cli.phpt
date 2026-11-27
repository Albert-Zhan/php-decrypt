--TEST--
Environment diagnostics checks real CLI settings, boundaries, filters and an opt-in write probe
--SKIPIF--
<?php
if (DIRECTORY_SEPARATOR !== '/' || !extension_loaded('decrypt') || !function_exists('proc_open')) die('skip POSIX, decrypt and proc_open required');
?>
--FILE--
<?php
require __DIR__ . '/helpers.inc';
require dirname(__DIR__) . '/tools/diagnose.php';

function diagnostic_run($settings, $arguments = array()) {
    $tool = dirname(__DIR__) . '/tools/diagnose.php';
    $argv = array_merge(array($tool), $arguments);
    return capture_run($settings, 'require ' . var_export($tool, true)
        . ';exit(decrypt_diagnostic_main(' . var_export($argv, true) . '));');
}
function diagnostic_checks($result) {
    $report = json_decode($result[1], true);
    if (!is_array($report)) throw new Exception('Invalid diagnostic JSON: ' . $result[1] . $result[2]);
    $checks = array();
    foreach ($report['checks'] as $check) $checks[$check['id']] = $check['status'];
    return array($report, $checks);
}

$root = realpath(sys_get_temp_dir()) . '/decrypt-diagnostics-' . uniqid();
$project = $root . '/project'; $output = $root . '/capture';
mkdir($project . '/vendor', 0700, true); mkdir($output);
$marker = $root . '/executed';
$source = $project . '/index.php';
file_put_contents($source, '<?php file_put_contents(' . var_export($marker, true) . ', "executed");');
file_put_contents($project . '/vendor/skip.php', '<?php return 1;');
file_put_contents($project . '/vendor-old.php', '<?php return 1;');
$settings = capture_settings($project, $output, array('opcache.enable_cli' => 0));
try {
    $result = diagnostic_run($settings, array('--source', $source, '--json'));
    list($report, $checks) = diagnostic_checks($result);
    capture_check($result[0] === 0 && $report['summary']['fail'] === 0 && $checks['module.decrypt'] === 'pass'
        && $checks['source.boundary'] === 'pass' && $report['ini']['decrypt.project_root']['local'] === $project
        && $report['runtime']['sapi'] === 'cli' && $report['runtime']['zts'] === (bool) PHP_ZTS
        && !file_exists($marker) && scandir($output) === array('.', '..', 'current', 'locks'),
        'diagnostic reports actual settings without executing source or writing probe files');

    $result = diagnostic_run($settings, array('--source', $source, '--probe-write', '--json'));
    list($report, $checks) = diagnostic_checks($result);
    capture_check($result[0] === 0 && $checks['output.probe'] === 'pass'
        && glob($output . '/.decrypt-diagnose-*') === array() && capture_files($output) === array(),
        'explicit probe verifies write lock rename and cleans up');

    $filtered = array_merge($settings, array('decrypt.exclude_paths' => '\'["vendor/"]\'', 'decrypt.max_capture_bytes' => '1'));
    list($report, $checks) = diagnostic_checks(diagnostic_run($filtered, array('--source', $project . '/vendor/skip.php', '--json')));
    list($otherReport, $otherChecks) = diagnostic_checks(diagnostic_run($filtered, array('--source', $project . '/vendor-old.php', '--json')));
    capture_check($checks['source.filter'] === 'warn' && $checks['source.size'] === 'warn'
        && $otherChecks['source.filter'] === 'pass', 'diagnostic applies path-segment exclusions and treats disk-size limits as warnings');

    file_put_contents($root . '/outside.php', '<?php return 1;');
    symlink($root . '/outside.php', $project . '/external.php');
    $result = diagnostic_run($settings, array('--source', $project . '/external.php', '--json'));
    list($report, $checks) = diagnostic_checks($result);
    capture_check($result[0] === 1 && $checks['source.boundary'] === 'fail', 'diagnostic checks physical source boundaries through symlinks');

    symlink($output, $root . '/output-link');
    $bad = array_merge($settings, array('decrypt.switch' => 'disable', 'decrypt.save_path' => $root . '/output-link'));
    $result = diagnostic_run($bad, array('--probe-write', '--json'));
    list($report, $checks) = diagnostic_checks($result);
    capture_check($result[0] === 1 && $checks['output.symlinks'] === 'fail' && $checks['output.probe'] === 'fail'
        && glob($output . '/.decrypt-diagnose-*') === array(), 'diagnostic rejects symlink output and skips probing it');

    $bad = array_merge($settings, array('decrypt.switch' => 'disable', 'decrypt.save_path' => $root));
    list($report, $checks) = diagnostic_checks(diagnostic_run($bad, array('--json')));
    capture_check($checks['paths.boundary'] === 'fail', 'diagnostic rejects output containing the project');

    symlink($root, $output . '/current/app');
    mkdir($project . '/app'); file_put_contents($project . '/app/a.php', '<?php return 1;');
    list($report, $checks) = diagnostic_checks(diagnostic_run($settings, array('--source', $project . '/app/a.php', '--json')));
    capture_check($checks['source.mirror'] === 'fail', 'diagnostic detects a symlink in the selected current mirror path');
    unlink($output . '/current/app');

    $disabled = array_merge($settings, array('decrypt.switch' => 'disable'));
    symlink($root . '/missing-index', $output . '/index.jsonl');
    list($report, $checks) = diagnostic_checks(diagnostic_run($disabled, array('--probe-write', '--json')));
    capture_check($checks['output.index'] === 'fail' && $checks['output.probe'] === 'fail', 'diagnostic rejects a dangling index symlink before probing');
    unlink($output . '/index.jsonl');
    rmdir($output . '/current'); file_put_contents($output . '/current', 'blocked');
    list($report, $checks) = diagnostic_checks(diagnostic_run($disabled, array('--json')));
    capture_check($checks['output.current'] === 'fail', 'diagnostic detects an existing file blocking the current directory');
    unlink($output . '/current'); mkdir($output . '/current');

    $restricted = array_merge($disabled, array('open_basedir' => $project . PATH_SEPARATOR . dirname(__DIR__)));
    list($report, $checks) = diagnostic_checks(diagnostic_run($restricted, array('--json')));
    capture_check($checks['output.path'] === 'fail' && isset($checks['open_basedir']), 'diagnostic explains output denied by open_basedir');
    $restricted['open_basedir'] .= PATH_SEPARATOR . $output;
    list($report, $checks) = diagnostic_checks(diagnostic_run($restricted, array('--json')));
    capture_check($checks['output.path'] === 'pass' && $checks['output.symlinks'] === 'warn',
        'diagnostic reports incomplete parent inspection under open_basedir');

    $bad = array_merge($settings, array('decrypt.switch' => 'disable', 'decrypt.exclude_paths' => '\'{}\'', 'decrypt.max_capture_bytes' => '-1'));
    $result = diagnostic_run($bad, array('--json'));
    list($report, $checks) = diagnostic_checks($result);
    capture_check($result[0] === 1 && $checks['capture.switch'] === 'fail' && $checks['filter.exclusions'] === 'fail'
        && $checks['filter.limit'] === 'fail', 'diagnostic explains disabled capture and invalid filters');

    $text = diagnostic_run($settings);
    $usage = diagnostic_run($settings, array('--source'));
    capture_check($text[0] === 0 && strpos($text[1], '[PASS] module.decrypt') !== false && $usage[0] === 2
        && strpos($usage[2], 'Usage:') !== false, 'diagnostic supports readable text and rejects incomplete arguments');

    $command = capture_quote(getenv('TEST_PHP_EXECUTABLE') ?: PHP_BINARY) . ' -n '
        . capture_quote(dirname(__DIR__) . '/tools/diagnose.php');
    $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    $text = stream_get_contents($pipes[1]); $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $status = proc_close($process);
    capture_check($status === 1 && strpos($text, '[FAIL] module.decrypt:') !== false && $errors === '',
        'standalone diagnostic starts without decrypt or isolated shared JSON dependencies');
} finally { capture_remove($root); }

capture_check(decrypt_diagnostic_limit(' 2m ') === 2097152 && decrypt_diagnostic_limit((string) PHP_INT_MAX) === PHP_INT_MAX
    && decrypt_diagnostic_limit((string) PHP_INT_MAX . 'K') === false && decrypt_diagnostic_limit('1.5M') === false
    && decrypt_diagnostic_limit('1 M') === false, 'size parser preserves extension units and overflow boundaries');
capture_check(decrypt_diagnostic_exclusions('["a\\\\b.php","vendor///"]') === array('a\\b.php', 'vendor')
    && decrypt_diagnostic_exclusions('["a//b"]') === false && decrypt_diagnostic_exclusions('["../a"]') === false
    && decrypt_diagnostic_exclusions('{"a":"vendor"}') === false, 'exclusion parser preserves POSIX backslashes and rejects unsafe paths and JSON objects');
capture_check(decrypt_diagnostic_order(array('decrypt', 'beast'))[0] === 'pass'
    && decrypt_diagnostic_order(array('beast', 'decrypt'))[0] === 'fail'
    && decrypt_diagnostic_order(array('decrypt'))[0] === 'info', 'beast diagnostic distinguishes expected reversed and absent registration order');
?>
--EXPECT--
diagnostic reports actual settings without executing source or writing probe files
explicit probe verifies write lock rename and cleans up
diagnostic applies path-segment exclusions and treats disk-size limits as warnings
diagnostic checks physical source boundaries through symlinks
diagnostic rejects symlink output and skips probing it
diagnostic rejects output containing the project
diagnostic detects a symlink in the selected current mirror path
diagnostic rejects a dangling index symlink before probing
diagnostic detects an existing file blocking the current directory
diagnostic explains output denied by open_basedir
diagnostic reports incomplete parent inspection under open_basedir
diagnostic explains disabled capture and invalid filters
diagnostic supports readable text and rejects incomplete arguments
standalone diagnostic starts without decrypt or isolated shared JSON dependencies
size parser preserves extension units and overflow boundaries
exclusion parser preserves POSIX backslashes and rejects unsafe paths and JSON objects
beast diagnostic distinguishes expected reversed and absent registration order
