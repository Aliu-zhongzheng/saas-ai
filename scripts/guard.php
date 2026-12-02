<?php
/**
 * Script-level crash guard — ensures any uncaught Throwable / fatal error
 * terminates with exit code 1, never 0.
 *
 * Why: Laravel's exception handler (bootstrapped via kernel->bootstrap())
 * renders caught exceptions as HTTP-style error blocks and exits 0 by default.
 * Without this guard, a script that crashes mid-flow will silently exit 0
 * and look "all green" to automated runners.
 *
 * Usage: require __DIR__ . '/guard.php'; right AFTER kernel->bootstrap()
 *        in every test-*.php script.
 */

set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, "\n[UNCAUGHT] " . get_class($e) . ': ' . $e->getMessage() . "\n");
    fwrite(STDERR, $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
});

register_shutdown_function(function (): void {
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        fwrite(STDERR, "\n[FATAL] {$err['message']} at {$err['file']}:{$err['line']}\n");
        exit(1);
    }
});
