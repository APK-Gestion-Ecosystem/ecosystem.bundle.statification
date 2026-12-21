<?php

namespace Ecosystem\StatificationBundle\Service;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Psr\Http\Message\StreamInterface;

class SettingService
{
    private const SETTINGS_STATIFICATION_KEY = 'setting';
    private const SETTINGS_STATIFICATION_FILENAME = '%s_settings';
    private const SETTINGS_STATIFICATION_FILENAME_LEGACY = 'settings';

    private ?S3Client $client;

    public function __construct(
        private readonly string $bucket,
        ?S3Client $client = null
    ) {
        $this->client = $client;
    }

    /**
     * @return array{settings: array<string, mixed>, lastModified: ?\DateTimeInterface}|null
     */
    public function getSettingsWithMetadata(?string $locale = null, ?string $country = null): ?array
    {
        $resolvedCountry = $country !== null && $country !== '' ? strtolower($country) : 'es';
        $resolvedLocale = $locale !== null && $locale !== '' ? strtolower($locale) : $resolvedCountry;
        $keys = array_values(array_unique([
            sprintf(
                'statifications/%s/%s.json',
                self::SETTINGS_STATIFICATION_KEY,
                sprintf(self::SETTINGS_STATIFICATION_FILENAME, $resolvedCountry)
            ),
            sprintf(
                'statifications/%s/%s.json',
                self::SETTINGS_STATIFICATION_KEY,
                self::SETTINGS_STATIFICATION_FILENAME_LEGACY
            ),
        ]));

        $client = $this->getClient();
        foreach ($keys as $key) {
            try {
                $result = $client->getObject([
                    'Bucket' => $this->bucket,
                    'Key' => $key,
                ]);
            } catch (S3Exception) {
                continue;
            }

            $body = $result->get('Body');
            $rawContent = $body instanceof StreamInterface
                ? $body->getContents()
                : (is_string($body) ? $body : '');

            if ($rawContent === '') {
                continue;
            }

            try {
                $decoded = json_decode($rawContent, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }

            if (!is_array($decoded)) {
                continue;
            }

            $settings = $decoded[$resolvedLocale] ?? ($country !== null ? ($decoded[$resolvedCountry] ?? $decoded['es'] ?? null) : null);
            if (!is_array($settings)) {
                continue;
            }

            $lastModified = $result->get('LastModified');
            $lastModifiedDate = null;
            if ($lastModified instanceof \DateTimeInterface) {
                $lastModifiedDate = $lastModified;
            } elseif (is_string($lastModified) && $lastModified !== '') {
                try {
                    $lastModifiedDate = new \DateTimeImmutable($lastModified);
                } catch (\Exception) {
                    $lastModifiedDate = null;
                }
            }

            return [
                'settings' => $settings,
                'lastModified' => $lastModifiedDate,
            ];
        }

        return null;
    }

    public function getSettings(string $locale = 'es', ?string $country = null): ?array
    {
        $payload = $this->getSettingsWithMetadata($locale, $country);

        return $payload['settings'] ?? null;
    }

    public function getSetting(string $setting, string $locale = 'es', ?string $country = null): ?string
    {
        $settings = $this->getSettings($locale, $country);
        if ($settings === null || !isset($settings[$setting])) {
            return null;
        }

        return (string) $settings[$setting];
    }

    private function getClient(): S3Client
    {
        if ($this->client === null) {
            $region = getenv('AWS_REGION');
            $config = [
                'region' => is_string($region) && $region !== '' ? $region : 'eu-west-1',
                'version' => '2006-03-01',
            ];

            if (getenv('LOCALSTACK')) {
                $config['endpoint'] = 'http://localstack:4566';
                $config['credentials'] = false;
                $config['use_path_style_endpoint'] = true;
            }

            $this->client = new S3Client($config);
        }

        return $this->client;
    }
}
