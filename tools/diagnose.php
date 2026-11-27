<?php
/* Diagnose the current CLI runtime without executing the target application. */

function decrypt_diagnostic_check(&$checks, $id, $status, $message) {
    $checks[] = array('id' => $id, 'status' => $status, 'message' => $message);
}

function decrypt_diagnostic_within($path, $root) {
    return $path === $root || strpos($path, rtrim($root, '/') . '/') === 0;
}

function decrypt_diagnostic_limit($raw) {
    if (!preg_match('/\A[ \t\r\n\v\f]*([0-9]+)([kKmMgG]?)[ \t\r\n\v\f]*\z/', $raw, $matches)) return false;
    $value = 0;
    foreach (str_split($matches[1]) as $digit) {
        $digit = (int) $digit;
        if ($value > intdiv(PHP_INT_MAX - $digit, 10)) return false;
        $value = $value * 10 + $digit;
    }
    $unit = strtoupper($matches[2]);
    $multiplier = $unit === 'G' ? 1073741824 : ($unit === 'M' ? 1048576 : ($unit === 'K' ? 1024 : 1));
    return $value > intdiv(PHP_INT_MAX, $multiplier) ? false : $value * $multiplier;
}

function decrypt_diagnostic_exclusions($raw) {
    if (!function_exists('json_decode')) return false;
    // Decode objects as objects: {} must not accidentally become an empty list.
    $values = json_decode($raw, false, 64);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($values)) return false;
    $prefixes = array();
    foreach ($values as $value) {
        if (!is_string($value) || strpos($value, "\0") !== false) return false;
        $value = rtrim($value, '/');
        if ($value === '' || $value[0] === '/') return false;
        foreach (explode('/', $value) as $part) {
            if ($part === '' || $part === '.' || $part === '..') return false;
        }
        $prefixes[] = $value;
    }
    return $prefixes;
}

function decrypt_diagnostic_symlinks($path) {
    $prefix = '';
    $unknown = false;
    foreach (explode('/', $path) as $part) {
        if ($part === '') continue;
        $prefix .= '/' . $part;
        $stat = @lstat($prefix);
        if ($stat === false) { $unknown = true; continue; }
        if (($stat['mode'] & 0170000) === 0120000) return array('link', $prefix);
    }
    return array($unknown ? 'unknown' : 'clear', null);
}

function decrypt_diagnostic_directory(&$checks, $name, $raw) {
    if ($raw === '' || $raw[0] !== '/' || strpos($raw, "\0") !== false) {
        decrypt_diagnostic_check($checks, $name . '.path', 'fail', 'Set an existing absolute directory in decrypt.'
            . ($name === 'project' ? 'project_root.' : 'save_path.'));
        return false;
    }
    $real = @realpath($raw);
    if ($real === false || !@is_dir($real)) {
        decrypt_diagnostic_check($checks, $name . '.path', 'fail', 'Directory is missing, inaccessible, or blocked by open_basedir: ' . $raw);
        return false;
    }
    decrypt_diagnostic_check($checks, $name . '.path', 'pass', 'Physical directory: ' . $real);
    if ($name === 'output') {
        list($state, $link) = decrypt_diagnostic_symlinks($raw);
        decrypt_diagnostic_check($checks, 'output.symlinks', $state === 'link' ? 'fail' : ($state === 'unknown' ? 'warn' : 'pass'),
            $state === 'link' ? 'Output contains a symlink: ' . $link . '. Configure the physical path (pwd -P).'
            : ($state === 'unknown' ? 'Some parent components cannot be inspected, possibly due to open_basedir; symlink check is incomplete.'
            : 'Configured output path has no symlink components.'));
    } elseif ($real !== rtrim($raw, '/') && $raw !== '/') {
        decrypt_diagnostic_check($checks, 'project.physical', 'info', 'Source boundaries use realpath, including symlink targets.');
    }
    return $real;
}

function decrypt_diagnostic_order($modules) {
    $modules = array_map('strtolower', $modules);
    $decrypt = array_search('decrypt', $modules, true);
    $beast = array_search('beast', $modules, true);
    if ($beast === false) return array('info', 'beast is not loaded; no beast order check is needed.');
    if ($decrypt === false) return array('fail', 'beast is loaded but decrypt is missing.');
    if ($decrypt > $beast) return array('fail', 'Observed registration order is beast -> decrypt. Load extension=decrypt.so before extension=beast.so, then restart PHP/FPM.');
    return array('pass', 'Observed registration order is decrypt -> beast, matching the tested configuration. This does not inspect the active compiler hook chain.');
}

function decrypt_diagnostic_probe($root) {
    $directory = null;
    $handle = null;
    try {
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $candidate = $root . '/.decrypt-diagnose-' . bin2hex(random_bytes(12));
            if (@mkdir($candidate, 0700)) { $directory = $candidate; break; }
        }
        if ($directory === null) throw new RuntimeException('Cannot create a private probe directory.');
        $temporary = $directory . '/pending';
        $published = $directory . '/published';
        $handle = @fopen($temporary, 'x+b');
        if ($handle === false) throw new RuntimeException('Cannot create the probe file.');
        if (!@flock($handle, LOCK_EX | LOCK_NB)) throw new RuntimeException('Probe flock failed.');
        $bytes = "php-decrypt diagnostic\n\0";
        if (@fwrite($handle, $bytes) !== strlen($bytes) || !@fflush($handle)) throw new RuntimeException('Probe write/flush failed.');
        if (!@rename($temporary, $published) || @file_get_contents($published) !== $bytes) throw new RuntimeException('Probe rename/read-back failed.');
    } finally {
        if (is_resource($handle)) fclose($handle);
        if ($directory !== null) {
            $clean = true;
            foreach (array($directory . '/pending', $directory . '/published') as $file) {
                if (@file_exists($file) && !@unlink($file)) $clean = false;
            }
            if (!@rmdir($directory)) $clean = false;
            if (!$clean) throw new RuntimeException('Probe cleanup failed; inspect ' . $directory);
        }
    }
}

function decrypt_diagnostic_report($source, $probe) {
    $checks = array();
    $settings = extension_loaded('decrypt') ? ini_get_all('decrypt', true) : array();
    $ini = array();
    foreach ($settings as $name => $values) {
        $ini[$name] = array('global' => $values['global_value'], 'local' => $values['local_value']);
    }
    $runtime = array('php_binary' => PHP_BINARY, 'php_version' => PHP_VERSION, 'sapi' => PHP_SAPI,
        'zts' => (bool) PHP_ZTS, 'os' => PHP_OS, 'architecture' => php_uname('m'),
        'effective_uid' => function_exists('posix_geteuid') ? posix_geteuid() : null,
        'loaded_ini' => php_ini_loaded_file() ?: null, 'scanned_ini' => php_ini_scanned_files() ?: null,
        'decrypt_version' => phpversion('decrypt') ?: null, 'beast_version' => phpversion('beast') ?: null);
    decrypt_diagnostic_check($checks, 'runtime.scope', 'info', 'Checks describe this CLI process and its OS user only. FPM pool INI, user and permissions may differ. No target script is executed.');
    decrypt_diagnostic_check($checks, 'platform', DIRECTORY_SEPARATOR === '/' ? 'pass' : 'fail',
        DIRECTORY_SEPARATOR === '/' ? 'POSIX runtime.' : 'Native Windows is outside the supported diagnostic scope; use WSL or Linux containers.');
    foreach (array('hash', 'json', 'decrypt') as $module) {
        decrypt_diagnostic_check($checks, 'module.' . $module, extension_loaded($module) ? 'pass' : 'fail',
            extension_loaded($module) ? $module . ' is loaded.' : 'Load ' . $module . ' in this PHP runtime; inspect startup errors and the actual INI paths above.');
    }
    list($status, $message) = decrypt_diagnostic_order(get_loaded_extensions());
    decrypt_diagnostic_check($checks, 'beast.order', $status, $message);
    if ($settings) {
        $enabled = ini_get('decrypt.switch') === 'enable';
        decrypt_diagnostic_check($checks, 'capture.switch', $enabled ? 'pass' : 'fail',
            $enabled ? 'decrypt.switch is exactly enable.' : 'Set decrypt.switch=enable at process startup; ini_set() cannot enable capture.');
        if ($settings['decrypt.switch']['global_value'] !== 'enable' && $enabled) {
            decrypt_diagnostic_check($checks, 'capture.startup', 'warn', 'Local switch is enabled but startup/global switch is not. Compiler hooks are installed at module startup; a local value alone does not prove capture is active.');
        }
        decrypt_diagnostic_check($checks, 'capture.eval', ini_get('decrypt.capture_eval') ? 'pass' : 'warn',
            ini_get('decrypt.capture_eval') ? 'Eval capture is enabled.' : 'Eval capture is disabled; eval-only plaintext will not be saved.');
        if (!ini_get('decrypt.history') || !ini_get('decrypt.index')) {
            decrypt_diagnostic_check($checks, 'capture.history', 'warn', 'history or index is disabled; historical queries, verification and exports will be limited.');
        }
        $prefixes = decrypt_diagnostic_exclusions((string) ini_get('decrypt.exclude_paths'));
        $limit = decrypt_diagnostic_limit((string) ini_get('decrypt.max_capture_bytes'));
        decrypt_diagnostic_check($checks, 'filter.exclusions', $prefixes === false ? 'fail' : 'pass',
            $prefixes === false ? 'Invalid decrypt.exclude_paths; use a JSON array of literal project-relative paths without empty, dot or parent components.'
            : count($prefixes) . ' excluded path prefixes configured.');
        decrypt_diagnostic_check($checks, 'filter.limit', $limit === false ? 'fail' : 'pass',
            $limit === false ? 'Invalid decrypt.max_capture_bytes; use a non-negative integer with optional K/M/G, within PHP_INT_MAX.'
            : ($limit === 0 ? 'Capture size is unlimited.' : 'Capture size limit: ' . $limit . ' bytes, measured at the capture hook.'));
        if (($prefixes || $limit) && !ini_get('decrypt.log_skips')) {
            decrypt_diagnostic_check($checks, 'filter.logs', 'info', 'Set decrypt.log_skips=1 at startup to explain exclusions and size skips in PHP error_log.');
        }
        $project = decrypt_diagnostic_directory($checks, 'project', (string) ini_get('decrypt.project_root'));
        $output = decrypt_diagnostic_directory($checks, 'output', (string) ini_get('decrypt.save_path'));
        $safeOutput = $output !== false;
        if ($project !== false && $output !== false) {
            $bad = decrypt_diagnostic_within($project, $output);
            if ($bad) $safeOutput = false;
            decrypt_diagnostic_check($checks, 'paths.boundary', $bad ? 'fail' : 'pass', $bad
                ? 'Output equals or contains the project root; use a separate output directory.' : 'Output does not contain the project root.');
            if (!$bad && decrypt_diagnostic_within($output, $project)) {
                decrypt_diagnostic_check($checks, 'paths.output_inside', 'warn', 'Output is inside the project; this subtree is automatically excluded. Prefer an output directory outside the project and web root.');
            }
        }
        if ($output !== false) {
            list($state) = decrypt_diagnostic_symlinks((string) ini_get('decrypt.save_path'));
            if ($state === 'link') $safeOutput = false;
            $writable = @is_writable($output) && @is_executable($output);
            decrypt_diagnostic_check($checks, 'output.permissions', $writable ? 'pass' : 'fail', $writable
                ? 'Output appears writable/searchable by this CLI user; use --probe-write to test actual operations.' : 'Output is not writable/searchable by this CLI user.');
            foreach (array('current', 'locks', 'objects', 'eval') as $child) {
                if (($child === 'objects' && !ini_get('decrypt.history')) || ($child === 'eval' && !ini_get('decrypt.capture_eval'))) continue;
                $path = $output . '/' . $child;
                if (@is_link($path) || (@file_exists($path) && (!@is_dir($path) || !@is_writable($path) || !@is_executable($path)))) {
                    $safeOutput = false;
                    decrypt_diagnostic_check($checks, 'output.' . $child, 'fail', 'Existing output component is a symlink, not a directory, or not writable/searchable: ' . $path);
                }
            }
            $index = $output . '/index.jsonl';
            if (ini_get('decrypt.index') && (@is_link($index) || (@file_exists($index) && (!@is_file($index) || !@is_writable($index))))) {
                $safeOutput = false;
                decrypt_diagnostic_check($checks, 'output.index', 'fail', 'Existing index.jsonl is a symlink, not a regular file, or not writable.');
            }
        }
        if ($source !== null) {
            $realSource = @realpath($source);
            if ($realSource === false || !@is_file($realSource) || !@is_readable($realSource)) {
                decrypt_diagnostic_check($checks, 'source.path', 'fail', 'Source must be an existing readable local file, allowed by open_basedir.');
            } elseif ($project !== false) {
                $inside = decrypt_diagnostic_within($realSource, $project);
                decrypt_diagnostic_check($checks, 'source.boundary', $inside ? 'pass' : 'fail', $inside
                    ? 'Physical source is inside the project: ' . $realSource : 'Physical source is outside the project (including symlink targets): ' . $realSource);
                if ($inside) {
                    $relative = substr($realSource, strlen(rtrim($project, '/')) + 1);
                    $excluded = $output !== false && decrypt_diagnostic_within($realSource, $output);
                    if ($prefixes !== false) foreach ($prefixes as $prefix) {
                        if (decrypt_diagnostic_within($relative, $prefix)) $excluded = true;
                    }
                    decrypt_diagnostic_check($checks, 'source.filter', $excluded ? 'warn' : 'pass', $excluded
                        ? 'Source is excluded by a path rule or the output subtree.' : 'Source is not excluded by a path rule.');
                    $size = @filesize($realSource);
                    if ($limit !== false && $limit > 0 && $size !== false && $size > $limit) {
                        decrypt_diagnostic_check($checks, 'source.size', 'warn', 'On-disk size exceeds the capture limit. Encrypted file size may differ from plaintext at the hook; eval bodies are checked separately.');
                    }
                    if ($output !== false) {
                        list($state, $link) = decrypt_diagnostic_symlinks($output . '/current/' . $relative);
                        if ($state === 'link') decrypt_diagnostic_check($checks, 'source.mirror', 'fail', 'Current mirror path contains a symlink: ' . $link);
                    }
                }
            }
        }
        if ($probe) {
            if (!$safeOutput) {
                decrypt_diagnostic_check($checks, 'output.probe', 'fail', 'Write probe skipped because output path checks failed.');
            } else {
                try {
                    decrypt_diagnostic_probe($output);
                    decrypt_diagnostic_check($checks, 'output.probe', 'pass', 'Private mkdir, exclusive create, flock, write, flush, rename, read-back and cleanup succeeded. Does not test fsync, crash recovery or concurrent capture.');
                } catch (Throwable $error) {
                    decrypt_diagnostic_check($checks, 'output.probe', 'fail', $error->getMessage());
                }
            }
        }
    } elseif ($probe) {
        decrypt_diagnostic_check($checks, 'output.probe', 'fail', 'Write probe requires a loaded decrypt module and valid output configuration.');
    }
    $opcache = array();
    foreach (array('opcache.enable', 'opcache.enable_cli', 'opcache.file_cache', 'opcache.file_cache_only', 'opcache.preload') as $name) {
        $opcache[$name] = ini_get($name);
    }
    $active = false;
    $cacheStatus = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
    if (is_array($cacheStatus) && !empty($cacheStatus['opcache_enabled'])) $active = true;
    // File-cache-only configurations need attention even without shared-memory status.
    $possible = extension_loaded('Zend OPcache') && $opcache['opcache.enable'] && $opcache['opcache.enable_cli'];
    decrypt_diagnostic_check($checks, 'opcache', $active || $possible ? 'warn' : 'pass', $active || $possible
        ? 'OPcache is active or configured for this CLI. Cache hits may bypass file capture; use -d opcache.enable_cli=0 for capture runs. No cache was reset.'
        : 'OPcache is not active for this CLI. FPM may still enable it; inspect the FPM configuration separately.');
    if (ini_get('open_basedir')) decrypt_diagnostic_check($checks, 'open_basedir', 'info', 'open_basedir is active; project, output and diagnostic files must be allowed.');
    $summary = array('fail' => 0, 'warn' => 0, 'pass' => 0, 'info' => 0);
    foreach ($checks as $check) ++$summary[$check['status']];
    return array('schema' => 1, 'runtime' => $runtime, 'ini' => $ini, 'open_basedir' => ini_get('open_basedir'),
        'error_log' => ini_get('error_log'), 'opcache' => $opcache, 'checks' => $checks, 'summary' => $summary);
}

function decrypt_diagnostic_text($value) {
    return preg_replace_callback('/[\x00-\x1f\x7f]/', function ($match) {
        return sprintf('\\x%02x', ord($match[0]));
    }, (string) $value);
}

function decrypt_diagnostic_main($arguments) {
    if (PHP_SAPI !== 'cli') { file_put_contents('php://stderr', "Run diagnostics with PHP CLI.\n"); return 2; }
    $source = null; $probe = false; $json = false;
    $usage = "Usage: php [PHP OPTIONS] tools/diagnose.php [--source FILE] [--probe-write] [--json]\n";
    for ($i = 1; $i < count($arguments); ++$i) {
        if ($arguments[$i] === '--help' && count($arguments) === 2) {
            echo $usage, "Checks this CLI runtime. Does not execute FILE. --probe-write creates and removes a private output probe.\n";
            return 0;
        }
        if ($arguments[$i] === '--source' && $source === null && isset($arguments[$i + 1]) && substr($arguments[$i + 1], 0, 2) !== '--') {
            $source = $arguments[++$i];
        } elseif ($arguments[$i] === '--probe-write' && !$probe) $probe = true;
        elseif ($arguments[$i] === '--json' && !$json) $json = true;
        else { fwrite(STDERR, $usage); return 2; }
    }
    $report = decrypt_diagnostic_report($source, $probe);
    if ($json) {
        if (!function_exists('json_encode')) { fwrite(STDERR, "JSON output requires the json module.\n"); return 1; }
        $encoded = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false) { fwrite(STDERR, "Cannot encode diagnostic report.\n"); return 1; }
        echo $encoded, "\n";
    } else {
        echo "PHP Decrypt environment diagnostics\n";
        foreach ($report['runtime'] as $key => $value) {
            echo $key, ': ', decrypt_diagnostic_text(is_bool($value) ? ($value ? 'yes' : 'no') : ($value === null ? '(none)' : $value)), "\n";
        }
        foreach ($report['ini'] as $name => $values) {
            echo $name, ': ', decrypt_diagnostic_text($values['local']), ' (global: ', decrypt_diagnostic_text($values['global']), ")\n";
        }
        echo 'open_basedir: ', decrypt_diagnostic_text($report['open_basedir']), "\nerror_log: ", decrypt_diagnostic_text($report['error_log']), "\n";
        foreach ($report['opcache'] as $name => $value) echo $name, ': ', decrypt_diagnostic_text($value === false ? '(unavailable)' : $value), "\n";
        foreach ($report['checks'] as $check) echo '[', strtoupper($check['status']), '] ', $check['id'], ': ', decrypt_diagnostic_text($check['message']), "\n";
        printf("Summary: %d failed, %d warnings.\n", $report['summary']['fail'], $report['summary']['warn']);
    }
    return $report['summary']['fail'] > 0 ? 1 : 0;
}

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(decrypt_diagnostic_main($argv));
}
