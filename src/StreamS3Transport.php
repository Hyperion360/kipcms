<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * The real transport: PHP streams over HTTPS, so no extension beyond core is needed. It needs
 * allow_url_fopen. Never constructed by the test suite.
 */
final class StreamS3Transport implements S3Transport
{
    public function __construct(private readonly int $timeoutSeconds = 30)
    {
    }

    public function send(string $method, string $url, array $headers, string $body): array
    {
        if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            throw new S3Exception('KIP_E_S3_HTTP: allow_url_fopen is off in this PHP, so the S3 upload cannot make its HTTPS requests. Enable it in php.ini for the CLI.');
        }
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body,
            'timeout' => $this->timeoutSeconds, 'ignore_errors' => true, 'follow_location' => 0,
        ], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $fp = @fopen($url, 'rb', false, $ctx);
        $status = 0;
        $out = [];
        $body = '';
        if ($fp !== false) {
            $wrapper = stream_get_meta_data($fp)['wrapper_data'] ?? [];
            if ($method !== 'HEAD') {
                $body = (string) stream_get_contents($fp, 16 * 1024 * 1024);
            }
            fclose($fp);
            foreach (is_array($wrapper) ? $wrapper : [] as $h) {
                if (!is_string($h)) {
                    continue;
                }
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m) === 1) {
                    $status = (int) $m[1];
                    $out = [];
                } elseif (str_contains($h, ':')) {
                    [$name, $value] = explode(':', $h, 2);
                    $out[strtolower(trim($name))] = trim($value);
                }
            }
        }
        if ($status === 0) {
            throw new S3Exception('KIP_E_S3_HTTP: no response from ' . (string) parse_url($url, PHP_URL_HOST) . '. Check the network from this host.');
        }
        return ['status' => $status, 'headers' => $out, 'body' => $body];
    }
}
