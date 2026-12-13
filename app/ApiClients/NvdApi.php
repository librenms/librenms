<?php

/**
 * NvdApi.php
 *
 * Thin client over the NIST NVD REST API (v2). Builds requests through
 * LibreNMS\Util\Http so the configured proxy and User-Agent are applied, and
 * sends the optional NVD API key. Callers are responsible for pacing requests
 * to stay inside NVD's rate limit; this client does not retry 429 responses.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 LibreNMS Contributors
 */

namespace App\ApiClients;

use App\Facades\LibrenmsConfig;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use LibreNMS\Util\Http;

class NvdApi extends BaseApi
{
    protected int $timeout = 40;

    public function __construct()
    {
        $base = (string) LibrenmsConfig::get('nvd.base_url', 'https://services.nvd.nist.gov/rest/json');
        $this->base_uri = rtrim($base, '/') . '/';
    }

    protected function getClient(): PendingRequest
    {
        $client = Http::client()
            ->baseUrl($this->base_uri)
            ->timeout($this->timeout)
            ->acceptJson()
            // Transport/5xx hiccups retry; 429 does not (the caller paces requests).
            ->retry(3, 2000, when: fn (\Throwable $e): bool => ! ($e instanceof RequestException && $e->response->status() === 429), throw: false);

        $key = (string) LibrenmsConfig::get('nvd.api_key', '');
        if ($key !== '') {
            $client = $client->withHeaders(['apiKey' => $key]);
        }

        return $client;
    }

    /**
     * Query the CVE endpoint. Returns the decoded response (totalResults, vulnerabilities).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function cves(array $params): array
    {
      $query = str_replace(['%3A', '%2A'], [':', '*'], http_build_query($params));

      return $this->getClient()->get('cves/2.0?' . $query)->throw()->json() ?? [];
    }

    /**
     * Search the CPE dictionary (keyword search). Returns the decoded response.
     *
     * @return array<string, mixed>
     */
    public function cpes(string $keyword, int $limit = 500): array
    {
        return $this->getClient()->get('cpes/2.0', [
            'keywordSearch' => $keyword,
            'resultsPerPage' => $limit,
        ])->throw()->json() ?? [];
    }
}
