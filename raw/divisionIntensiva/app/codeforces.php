<?php
declare(strict_types=1);

function codeforces(string $method, array $params = []): array
{
    static $last = 0.0;
    $wait = 2.1 - (microtime(true) - $last);
    if ($wait > 0) {
        usleep((int) ($wait * 1000000));
    }
    $last = microtime(true);
    $curl = curl_init('https://codeforces.com/api/' . $method . '?' . http_build_query($params));
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => 'DivisionIntensiva/1.0',
    ]);
    try {
        $body = curl_exec($curl);
        $data = is_string($body) ? json_decode($body, true) : null;
        if (curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200 || ($data['status'] ?? null) !== 'OK') {
            throw new RuntimeException("Codeforces: falló $method");
        }
        return $data['result'];
    } finally {
        curl_close($curl);
    }
}
