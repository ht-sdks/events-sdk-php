<?php

declare(strict_types=1);

namespace Hightouch\Consumer;

class LibCurl extends QueueConsumer
{
    protected string $type = 'LibCurl';

    private string $host = 'https://us-east-1.hightouch-events.com';
    private int $timeout = 0; // infinite
    private int $connectTimeout = 300;

    /**
     * @param string $writeKey
     * @param array $options
     */
    public function __construct(string $writeKey, array $options = [])
    {
        parent::__construct($writeKey, $options);

        if (isset($options['host'])) {
            $this->host = $options['host'];
        }

        if (isset($options['timeout'], $options['curl_timeout'])) {
            $this->timeout = $options['timeout'] || $options['curl_timeout'];
        }

        if (isset($options['connecttimeout'], $options['curl_connecttimeout'])) {
            $this->connectTimeout = $options['connecttimeout'] || $options['curl_connecttimeout'];
        }
    }

    /**
     * Make a sync request to our API. If debug is
     * enabled, we wait for the response
     * and retry once to diminish impact on performance.
     * @param array $messages array of all the messages to send
     * @return bool whether the request succeeded
     */
    protected function flushBatch(array $messages): bool
    {
        $body = $this->payload($messages);
        $payload = json_encode($body);

        if ($this->compress_request) {
            $payload = gzencode($payload);
        }

        $url = "$this->host/v1/batch";

        $backoff = 100; // Set initial waiting time to 100ms

        while ($backoff < $this->max_backoff_ms) {
            // open connection
            $ch = curl_init();

            // set the url, number of POST vars, POST data
            curl_setopt($ch, CURLOPT_USERPWD, $this->writeKey . ':');
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $this->connectTimeout);

            // set variables for headers
            $header = [];
            $header[] = 'Content-Type: application/json';

            if ($this->compress_request) {
                $header[] = 'Content-Encoding: gzip';
            }

            // Send user agent in the form of {library_name}/{library_version} as per RFC 7231.
            $library = $messages[0]['context']['library'];
            $libName = $library['name'];
            $libVersion = $library['version'];
            $header[] = "User-Agent: $libName/$libVersion";

            curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

            $responseContent = curl_exec($ch);

            $errorCode = curl_errno($ch);
            if ($errorCode !== 0) {
                $this->handleError($errorCode, curl_error($ch));
                $retryable = in_array($errorCode, [
                    CURLE_COULDNT_CONNECT,
                    CURLE_OPERATION_TIMEDOUT,
                    CURLE_GOT_NOTHING,
                    CURLE_SEND_ERROR,
                    CURLE_RECV_ERROR,
                ], true);
                if (!$retryable || $backoff * 2 >= $this->max_backoff_ms) {
                    return false;
                }

                unset($ch);
                usleep($backoff * 1000);
                $backoff *= 2;
                continue;
            }

            $responseCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);

            if ($responseCode !== 200) {
                // log error
                $this->handleError($responseCode, $responseContent);

                if (self::isTransientHttpStatus($responseCode)) {
                    // Retry timeouts, rate limits, and server errors.
                    usleep($backoff * 1000);
                    $backoff *= 2;
                } elseif ($responseCode >= 400) {
                    return false;
                }
            } else {
                return true;
            }
        }

        return false;
    }
}
