<?php
/**
 * Request tracing + game-event logging subsystem (RECONSTRUCTED).
 *
 * Arka plan: Orijinal instrumentation dosyası "test kodu" temizliği sırasında silinmiş.
 * req.php bu fonksiyonları HER istekte (bazıları guard'sız, örn. sf_begin_request_trace @ ~4569)
 * çağırıyor → tanımsız olunca fatal → tüm istekler ölüyordu. Bu dosya onları güvenli, ayar-güdümlü
 * biçimde geri getirir:
 *   - $sf_enable_logging === false (varsayılan) iken TAM NO-OP (oyun davranışını değiştirmez).
 *   - true iken $sf_log_dir altındaki kanal dosyalarına JSON satırı yazar ($sf_log_channels'a göre).
 * Hiçbiri yanıtı (response) echo ETMEZ; yalnız kayıt tutar. function_exists ile korunur:
 * gerçek orijinal dosya bir gün gelirse çakışma olmaz.
 */

if (!function_exists('sf_trace_write')) {
    function sf_trace_write($channel, array $data)
    {
        if (empty($GLOBALS['sf_enable_logging'])) {
            return; // logging kapalı → ucuz no-op
        }
        $channels = isset($GLOBALS['sf_log_channels']) && is_array($GLOBALS['sf_log_channels'])
            ? $GLOBALS['sf_log_channels']
            : ['request', 'response', 'event', 'error'];
        if (!in_array($channel, $channels, true)) {
            return;
        }
        $dir = isset($GLOBALS['sf_log_dir']) && $GLOBALS['sf_log_dir'] !== ''
            ? $GLOBALS['sf_log_dir']
            : (__DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'log');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $entry = [
            't'       => date('Y-m-d H:i:s'),
            'channel' => $channel,
            'ctx'     => $GLOBALS['sf_trace_ctx'] ?? [],
            'data'    => $data,
        ];
        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($line === false) {
            return;
        }
        $max = (int) ($GLOBALS['sf_log_max_string_length'] ?? 250000);
        if ($max > 0 && strlen($line) > $max) {
            $line = substr($line, 0, $max);
        }
        @file_put_contents(
            $dir . DIRECTORY_SEPARATOR . $channel . '.log',
            $line . "\n",
            FILE_APPEND | LOCK_EX
        );
    }
}

if (!function_exists('sf_begin_request_trace')) {
    function sf_begin_request_trace($ctx = [])
    {
        $GLOBALS['sf_trace_ctx']   = is_array($ctx) ? $ctx : [];
        $GLOBALS['sf_trace_start'] = microtime(true);
        sf_trace_write('request', is_array($ctx) ? $ctx : []);
    }
}

if (!function_exists('sf_set_request_context')) {
    function sf_set_request_context($ctx = [])
    {
        if (!isset($GLOBALS['sf_trace_ctx']) || !is_array($GLOBALS['sf_trace_ctx'])) {
            $GLOBALS['sf_trace_ctx'] = [];
        }
        if (is_array($ctx)) {
            $GLOBALS['sf_trace_ctx'] = array_merge($GLOBALS['sf_trace_ctx'], $ctx);
        }
    }
}

if (!function_exists('sf_log_game_event')) {
    function sf_log_game_event($event, $data = [])
    {
        sf_trace_write('event', ['event' => (string) $event] + (is_array($data) ? $data : ['value' => $data]));
    }
}

if (!function_exists('sf_finish_request_trace')) {
    function sf_finish_request_trace($info = [])
    {
        $data = is_array($info) ? $info : ['info' => $info];
        if (isset($GLOBALS['sf_trace_start'])) {
            $data['duration_ms'] = round((microtime(true) - $GLOBALS['sf_trace_start']) * 1000, 2);
        }
        sf_trace_write('response', $data);
    }
}
