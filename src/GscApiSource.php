<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * Reads one day of Search Console numbers with a service account the owner creates for free.
 *
 * The credential is a JSON key file whose path comes from config or the environment, never from
 * the repo. A signed assertion (RS256, needs ext-openssl) is exchanged for a short-lived access
 * token, which then queries the search analytics endpoint once for pages and once for queries.
 * Every failure becomes a GscException with a KIP_E_GSC_* code and the next step to take.
 */
final class GscApiSource implements GscSource
{
    public const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const QUERY_URL = 'https://searchconsole.googleapis.com/webmasters/v3/sites/%s/searchAnalytics/query';
    private const ROW_LIMIT = 25000;
    private const MAX_PAGES = 8;

    /** @param (\Closure(): int)|null $clock unix seconds, for the assertion's timestamps */
    public function __construct(
        private readonly GscTransport $transport,
        private readonly string $credentialsFile,
        private readonly string $siteUrl,
        private readonly ?\Closure $clock = null,
    ) {
    }

    public function day(string $date): array
    {
        if ($this->siteUrl === '') {
            throw new GscException('KIP_E_GSC_SITE: no Search Console property is configured. Set KIP_GSC_SITE to the property exactly as Search Console lists it, for example https://example.com/ or sc-domain:example.com.');
        }
        $token = $this->accessToken();
        $pages = [];
        foreach ($this->rows($token, $date, 'page') as $r) {
            $pages[] = ['url' => $r['key'], 'clicks' => $r['clicks'], 'impressions' => $r['impressions'], 'ctr' => $r['ctr'], 'position' => $r['position']];
        }
        $queries = [];
        foreach ($this->rows($token, $date, 'query') as $r) {
            $queries[] = ['query' => $r['key'], 'clicks' => $r['clicks'], 'impressions' => $r['impressions'], 'position' => $r['position']];
        }
        return ['pages' => $pages, 'queries' => $queries];
    }

    /** @return list<array{key: string, clicks: int, impressions: int, ctr: float, position: float}> */
    private function rows(string $token, string $date, string $dimension): array
    {
        $out = [];
        for ($i = 0; $i < self::MAX_PAGES; $i++) {
            $body = json_encode(['startDate' => $date, 'endDate' => $date, 'dimensions' => [$dimension], 'rowLimit' => self::ROW_LIMIT, 'startRow' => $i * self::ROW_LIMIT], JSON_THROW_ON_ERROR);
            $res = $this->transport->post(sprintf(self::QUERY_URL, rawurlencode($this->siteUrl)), ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'], $body);
            $data = json_decode($res['body'], true);
            if ($res['status'] !== 200 || !is_array($data)) {
                $why = is_array($data) && is_array($data['error'] ?? null) && is_string($data['error']['message'] ?? null) ? $data['error']['message'] : 'status ' . $res['status'];
                throw new GscException("KIP_E_GSC_API: Search Console refused the $dimension query for $date ($why). Check that the service account is added as a user on the property.");
            }
            $rows = is_array($data['rows'] ?? null) ? $data['rows'] : [];
            foreach ($rows as $r) {
                $key = is_array($r) && is_array($r['keys'] ?? null) && is_string($r['keys'][0] ?? null) ? $r['keys'][0] : null;
                if ($key === null) {
                    throw new GscException("KIP_E_GSC_SHAPE: a $dimension row for $date had no key. The API response was not what this importer expects.");
                }
                $out[] = [
                    'key' => $key,
                    'clicks' => (int) ($r['clicks'] ?? 0),
                    'impressions' => (int) ($r['impressions'] ?? 0),
                    'ctr' => (float) ($r['ctr'] ?? 0),
                    'position' => (float) ($r['position'] ?? 0),
                ];
            }
            if (count($rows) < self::ROW_LIMIT) {
                return $out;
            }
        }
        return $out;
    }

    private function accessToken(): string
    {
        $assertion = $this->assertion();
        $res = $this->transport->post(
            self::TOKEN_URL,
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion]),
        );
        $data = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !is_array($data) || !is_string($data['access_token'] ?? null) || $data['access_token'] === '') {
            $why = is_array($data) && is_string($data['error_description'] ?? null) ? $data['error_description'] : 'status ' . $res['status'];
            throw new GscException("KIP_E_GSC_AUTH: Google would not issue an access token ($why). Check the service account key is current and not disabled.");
        }
        return $data['access_token'];
    }

    /** The signed JWT assertion. Loud and specific when the key file or ext-openssl is missing. */
    private function assertion(): string
    {
        if ($this->credentialsFile === '') {
            throw new GscException('KIP_E_GSC_CREDENTIALS: no service account key is configured. Set KIP_GSC_CREDENTIALS to the path of the JSON key file (kept outside the repo).');
        }
        $raw = @file_get_contents($this->credentialsFile);
        $key = $raw === false ? null : json_decode($raw, true);
        if ($raw === false || !is_array($key)) {
            throw new GscException('KIP_E_GSC_CREDENTIALS: cannot read a JSON key at ' . $this->credentialsFile . '. Check the path and that the file is the service account key as downloaded.');
        }
        $email = $key['client_email'] ?? null;
        $pem = $key['private_key'] ?? null;
        if (!is_string($email) || $email === '' || !is_string($pem) || $pem === '') {
            throw new GscException('KIP_E_GSC_CREDENTIALS: the key file has no client_email or private_key. Download a fresh JSON key for the service account.');
        }
        if (!function_exists('openssl_sign')) {
            throw new GscException('KIP_E_GSC_OPENSSL: signing the Google sign-in assertion needs ext-openssl, which this PHP does not have. Enable the openssl extension for the CLI; no other library will be added.');
        }
        $priv = @openssl_pkey_get_private($pem);
        if ($priv === false) {
            throw new GscException('KIP_E_GSC_CREDENTIALS: the private_key in the key file is not readable. Download a fresh JSON key for the service account.');
        }
        $now = ($this->clock ?? static fn(): int => time())();
        $head = self::b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = self::b64(json_encode(['iss' => $email, 'scope' => self::SCOPE, 'aud' => self::TOKEN_URL, 'iat' => $now, 'exp' => $now + 3600], JSON_THROW_ON_ERROR));
        $signature = '';
        if (!openssl_sign("$head.$claims", $signature, $priv, OPENSSL_ALGO_SHA256)) {
            throw new GscException('KIP_E_GSC_OPENSSL: signing the assertion failed. The private key may be malformed.');
        }
        return "$head.$claims." . self::b64($signature);
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
