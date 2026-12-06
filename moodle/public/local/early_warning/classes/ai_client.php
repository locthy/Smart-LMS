<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * HTTP client for the FastAPI Early Warning Risk Prediction service.
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_early_warning;

defined('MOODLE_INTERNAL') || die();

/**
 * Sends extracted student feature vectors to FastAPI (/early-warning/predict*) and parses CatBoost + TreeSHAP responses.
 */
class ai_client {
    /** @var string Base URL of the FastAPI AI service. */
    private string $baseurl;

    /** @var string Shared API key for server-to-server authentication. */
    private string $apikey;

    /** @var int Request timeout in seconds. */
    private int $timeout;

    /**
     * Constructor.
     *
     * @param string|null $baseurl Optional explicit base URL override.
     * @param string|null $apikey Optional explicit API key override.
     * @param int $timeout HTTP timeout in seconds.
     */
    public function __construct(?string $baseurl = null, ?string $apikey = null, int $timeout = 15) {
        $cfgurl = get_config('local_early_warning', 'serviceurl');
        $cfgkey = get_config('local_early_warning', 'apikey');

        $envurl = getenv('AI_SERVICE_URL') ?: 'http://ai-service:8001';
        $envkey = getenv('AI_SERVICE_KEY') ?: (getenv('RAG_API_KEY') ?: 'smartlms-dev-key');

        $this->baseurl = rtrim((string)($baseurl ?: ($cfgurl ?: $envurl)), '/');
        $this->apikey = (string)($apikey !== null ? $apikey : ($cfgkey ?: $envkey));
        $this->timeout = max(3, $timeout);
    }

    /**
     * Build a Moodle curl client configured for internal service calls.
     *
     * @return \curl
     */
    private function create_curl(): \curl {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $curl = new \curl(['ignoresecurity' => true]);
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        if ($this->apikey !== '') {
            $headers[] = 'X-API-Key: ' . $this->apikey;
        }
        $curl->setHeader($headers);
        return $curl;
    }

    /**
     * Execute a POST JSON request and decode the response, throwing on any failure.
     *
     * @param string $path Endpoint path (e.g. '/early-warning/predict').
     * @param array $payload JSON-serializable payload.
     * @return \stdClass Decoded JSON response object.
     * @throws \moodle_exception When FastAPI is unreachable or returns an error.
     */
    private function post_json(string $path, array $payload): \stdClass {
        $url = $this->baseurl . $path;
        $curl = $this->create_curl();
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $response = $curl->post($url, $body, [
            'CURLOPT_TIMEOUT' => $this->timeout,
            'CURLOPT_CONNECTTIMEOUT' => min(5, $this->timeout),
        ]);

        $info = $curl->get_info();
        $httpcode = (int)($info['http_code'] ?? 0);

        if ($curl->get_errno() || $httpcode === 0) {
            throw new \moodle_exception(
                'serviceunavailable',
                'local_early_warning',
                '',
                $url,
                $curl->error ?: 'Connection failed'
            );
        }

        $decoded = json_decode((string)$response);
        if (!is_object($decoded)) {
            throw new \moodle_exception(
                'invalidresponse',
                'local_early_warning',
                '',
                $httpcode,
                substr((string)$response, 0, 300)
            );
        }

        if ($httpcode >= 400) {
            $detail = $decoded->detail ?? ('HTTP ' . $httpcode);
            throw new \moodle_exception(
                'serviceerror',
                'local_early_warning',
                '',
                is_string($detail) ? $detail : json_encode($detail)
            );
        }

        return $decoded;
    }

    /**
     * Predict risk for a single student feature vector.
     *
     * @param array $features Feature dictionary matching FastAPI RiskPredictRequest.
     * @return \stdClass Prediction result with risk_level, risk_score, shap_contributions, top_features.
     * @throws \moodle_exception
     */
    public function predict(array $features): \stdClass {
        return $this->post_json('/early-warning/predict', $features);
    }

    /**
     * Predict risk for a batch of student feature vectors.
     *
     * @param array $items List of feature dictionaries.
     * @return array List of prediction result objects in the same order.
     * @throws \moodle_exception
     */
    public function predict_batch(array $items): array {
        if (empty($items)) {
            return [];
        }
        $res = $this->post_json('/early-warning/predict-batch', ['items' => array_values($items)]);
        if (!isset($res->predictions) || !is_array($res->predictions)) {
            throw new \moodle_exception(
                'invalidresponse',
                'local_early_warning',
                '',
                200,
                'Missing predictions array in /early-warning/predict-batch response.'
            );
        }
        return $res->predictions;
    }
}
