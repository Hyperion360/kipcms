<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * The real transport: PHP streams over HTTPS, so no extension beyond core is needed. It needs
 * allow_url_fopen; without it the import fails loudly rather than silently doing nothing.
 * Never constructed by the test suite.
 */
final class StreamGscTransport implements GscTransport
{
    public function __construct(private readonly int $timeoutSeconds = 20)
    {
    }

    public function post(string $url, array $headers, string $body): array
    {
        if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            throw new GscException('KIP_E_GSC_HTTP: allow_url_fopen is off in this PHP, so the Search Console import cannot make its HTTPS requests. Enable it in php.ini for the CLI.');
        }
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        $ctx = stream_context_create(['http' => [
            'method' => 'POST', 'header' => implode("\r\n", $lines), 'content' => $body,
            'timeout' => $this->timeoutSeconds, 'ignore_errors' => true,
        ], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $fp = @fopen($url, 'rb', false, $ctx);
        $raw = false;
        $status = 0;
        if ($fp !== false) {
            $raw = stream_get_contents($fp);
            $wrapper = stream_get_meta_data($fp)['wrapper_data'] ?? [];
            fclose($fp);
            foreach (is_array($wrapper) ? $wrapper : [] as $h) {
                if (is_string($h) && preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m) === 1) {
                    $status = (int) $m[1];
                }
            }
        }
        if ($raw === false || $status === 0) {
            throw new GscException('KIP_E_GSC_HTTP: no response from ' . (string) parse_url($url, PHP_URL_HOST) . '. Check the network from this host.');
        }
        return ['status' => $status, 'body' => $raw];
    }
}
