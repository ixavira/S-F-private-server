<?php
/**
 * Diagnostic file logger for the S&F private server.
 *
 * Amaç: fatal / uncaught exception / warning'leri DOSYAYA yaz (log/error.log).
 * display_errors ASLA açılmaz (S&F yanıt protokolünü bozar). error_reporting(0)
 * olsa bile custom handler'lar çalışır; böylece "+" butonu gibi 500'lerin
 * gerçek sebebi loglanır. Kapatmak için settings.php'de $sf_error_log_to_file=false.
 *
 * Bu dosya güvenli/geri-alınabilir bir eklentidir; oyun mantığını değiştirmez.
 */

if (!defined('SF_ERRLOG_INIT')) {
    define('SF_ERRLOG_INIT', 1);

    $sf_errlog_enabled = !isset($GLOBALS['sf_error_log_to_file']) || $GLOBALS['sf_error_log_to_file'] !== false;

    if ($sf_errlog_enabled) {
        @ini_set('display_errors', '0'); // güvenlik: yanıta hata sızmasın

        $sf_errlog_dir = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'log';
        if (!is_dir($sf_errlog_dir)) {
            @mkdir($sf_errlog_dir, 0775, true);
        }
        $GLOBALS['SF_ERRLOG_FILE'] = $sf_errlog_dir . DIRECTORY_SEPARATOR . 'error.log';

        if (!function_exists('sf_errlog_write')) {
            function sf_errlog_write($type, $msg, $file = '', $line = 0, $trace = '')
            {
                $target = $GLOBALS['SF_ERRLOG_FILE'] ?? null;
                if (!$target) {
                    return;
                }
                $reqSnippet = isset($_GET['req']) ? substr((string) $_GET['req'], 0, 80) : '';
                /* ⚠️ KORUMALI ÇAĞRI (D-125). Cloudflare arkasında ham
                   `REMOTE_ADDR` CF kenar IP'sidir ve hata kaydı işe yaramaz
                   hale gelir ("hangi oyuncu bu hatayı aldı?" cevapsız kalır).
                   AMA burası en alt katman: bir HATA yazarken çalışıyor ve
                   `Misc` henüz yüklenmemiş olabilir. Bir kaydedicinin kendisi
                   ölümcül hata üretemez → `class_exists` ile korunuyor. */
                $ip = class_exists('Misc', false)
                    ? (Misc::getRegistrationIp() ?: 'cli')
                    : ($_SERVER['REMOTE_ADDR'] ?? 'cli');
                $entry = '[' . date('Y-m-d H:i:s') . '] ' . $type . ': ' . $msg
                    . ($file !== '' ? " in {$file}:{$line}" : '')
                    . " | ip={$ip}"
                    . ($reqSnippet !== '' ? " | req={$reqSnippet}" : '')
                    . ($trace !== '' ? "\n" . $trace : '')
                    . "\n";
                @file_put_contents($target, $entry, FILE_APPEND | LOCK_EX);
            }
        }

        // Uncaught exception → fatal 500 sebebi
        set_exception_handler(function ($e) {
            sf_errlog_write('EXCEPTION', $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString());
        });

        // Warning/notice → yalnız gerçek problemleri logla (deprecated/notice gürültüsünü atla)
        set_error_handler(function ($no, $str, $file = '', $line = 0) {
            if (in_array($no, [E_NOTICE, E_DEPRECATED, E_USER_NOTICE, E_USER_DEPRECATED, E_STRICT], true)) {
                return true; // yut, loglama, çıktı üretme
            }
            sf_errlog_write('ERROR(' . $no . ')', $str, $file, $line);
            return true; // çıktı üretme (display_errors zaten kapalı)
        });

        // Shutdown'da fatal yakala (undefined function / call vb.)
        register_shutdown_function(function () {
            $e = error_get_last();
            if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                sf_errlog_write('FATAL', $e['message'], $e['file'], $e['line']);
            }
        });
    }
}
