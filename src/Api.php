<?php

namespace EcoFlow;

use RuntimeException;

class Api
{
    private array $config;

    private Signer $signer;

    public function __construct(array $config)
    {
        $this->config = $config;

        $this->signer = new Signer();
    }

    public function getDevices(): array
    {
        return $this->request(
            'GET',
            '/iot-open/sign/device/list'
        );
    }

    public function getAllQuota(string $serial): array
    {
        return $this->request(
            'GET',
            '/iot-open/sign/device/quota/all',
            [
                'sn' => $serial
            ]
        );
    }

    public function getCertification(): array
    {
        return $this->request(
            'GET',
            '/iot-open/sign/certification'
        );
    }

    private function request(
        string $method,
        string $path,
        array $query = [],
        ?array $body = null
    ): array {

        $headers = $this->signer->createHeaders(
            $this->config['accessKey'],
            $this->config['secretKey'],
            $method === 'GET'
                ? $query
                : ($body ?? [])
        );

        $url = rtrim(
            $this->config['host'],
            '/'
        ) . $path;

        if (!empty($query)) {

            $url .= '?' . http_build_query($query);

        }

        Debug::log(
            'URL',
            $url
        );

        Debug::log(
            'HEADERS',
            $headers
        );

        $curl = curl_init($url);

        $curlHeaders = [];

        foreach ($headers as $name => $value) {

            $curlHeaders[] = $name . ': ' . $value;

        }

        if ($body !== null) {

            $curlHeaders[] =
                'Content-Type: application/json;charset=UTF-8';

        }

        curl_setopt_array($curl, [

            CURLOPT_RETURNTRANSFER => true,

            CURLOPT_CUSTOMREQUEST => $method,

            CURLOPT_HTTPHEADER => $curlHeaders,

            CURLOPT_CONNECTTIMEOUT => 15,

            CURLOPT_TIMEOUT => 30,

            CURLOPT_SSL_VERIFYPEER => $this->config['verifySSL'],

            CURLOPT_SSL_VERIFYHOST => $this->config['verifySSL'] ? 2 : 0

        ]);

        if ($body !== null) {

            curl_setopt(
                $curl,
                CURLOPT_POSTFIELDS,
                json_encode(
                    $body,
                    JSON_UNESCAPED_SLASHES
                )
            );

        }

        $response = curl_exec($curl);

        if ($response === false) {

            throw new RuntimeException(
                curl_error($curl)
            );

        }

        $status = curl_getinfo(
            $curl,
            CURLINFO_HTTP_CODE
        );

        curl_close($curl);

        Debug::log(
            'HTTP STATUS',
            $status
        );

        Debug::log(
            'RAW RESPONSE',
            $response
        );

        if ($status != 200) {

            throw new RuntimeException(
                "HTTP Error {$status}"
            );

        }

        return json_decode(
            $response,
            true,
            JSON_THROW_ON_ERROR
        );
    }
}