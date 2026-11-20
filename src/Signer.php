<?php

namespace EcoFlow;

class Signer
{
    public function createHeaders(
        string $accessKey,
        string $secretKey,
        array $params = []
    ): array {

        $nonce = (string) random_int(100000, 999999);
        $timestamp = (string) (int) (microtime(true) * 1000);

        $plain = $this->buildStringToSign(
            $accessKey,
            $nonce,
            $timestamp,
            $params
        );

        $sign = hash_hmac(
            'sha256',
            $plain,
            $secretKey
        );

        return [
            'accessKey' => $accessKey,
            'nonce' => $nonce,
            'timestamp' => $timestamp,
            'sign' => $sign
        ];
    }

    public function buildStringToSign(
        string $accessKey,
        string $nonce,
        string $timestamp,
        array $params = []
    ): string {

        $flat = [];

        $this->flatten(
            $params,
            '',
            $flat
        );

        ksort($flat, SORT_STRING);

        $parts = [];

        foreach ($flat as $key => $value) {

            $parts[] = $key . '=' . $value;

        }

        $parts[] = 'accessKey=' . $accessKey;
        $parts[] = 'nonce=' . $nonce;
        $parts[] = 'timestamp=' . $timestamp;

        return implode('&', $parts);
    }

    private function flatten(
        array $input,
        string $prefix,
        array &$output
    ): void {

        foreach ($input as $key => $value) {

            $name = $prefix === ''
                ? (string)$key
                : $prefix . '.' . $key;

            if (is_array($value)) {

                if (array_is_list($value)) {

                    foreach ($value as $index => $item) {

                        if (is_array($item)) {

                            $this->flatten(
                                $item,
                                $name . '[' . $index . ']',
                                $output
                            );

                        } else {

                            $output[
                                $name . '[' . $index . ']'
                            ] = (string)$item;

                        }

                    }

                } else {

                    $this->flatten(
                        $value,
                        $name,
                        $output
                    );

                }

            } else {

                if (is_bool($value)) {
                    $value = $value ? 'true' : 'false';
                }

                $output[$name] = (string)$value;

            }

        }

    }
}