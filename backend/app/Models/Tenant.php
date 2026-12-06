<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tenant extends Model
{
    use SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'status',
        'default_currency',
        'default_timezone',
        'settings',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'settings' => 'array',
        ];
    }

    /**
     * @return HasMany<Department, $this>
     */
    public function departments(): HasMany
    {
        return $this->hasMany(Department::class, 'tenant_id');
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'tenant_id');
    }

    /**
     * @return HasMany<Store, $this>
     */
    public function stores(): HasMany
    {
        return $this->hasMany(Store::class, 'tenant_id');
    }

    /**
     * @return HasMany<PlatformCredential, $this>
     */
    public function platformCredentials(): HasMany
    {
        return $this->hasMany(PlatformCredential::class, 'tenant_id');
    }

    /**
     * @return HasMany<AdAccount, $this>
     */
    public function adAccounts(): HasMany
    {
        return $this->hasMany(AdAccount::class, 'tenant_id');
    }

    /**
     * @return HasMany<DataPermissionScope, $this>
     */
    public function dataPermissionScopes(): HasMany
    {
        return $this->hasMany(DataPermissionScope::class, 'tenant_id');
    }

    /**
     * @return HasMany<ExchangeRate, $this>
     */
    public function exchangeRates(): HasMany
    {
        return $this->hasMany(ExchangeRate::class, 'tenant_id');
    }

    /**
     * @return HasMany<SystemDictionary, $this>
     */
    public function systemDictionaries(): HasMany
    {
        return $this->hasMany(SystemDictionary::class, 'tenant_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function maskedSettings(): array
    {
        $settings = $this->settings;

        if (! is_array($settings)) {
            return [];
        }

        return $this->maskSettingsArray($settings);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function maskSettingsArray(array $data): array
    {
        $masked = [];

        foreach ($data as $key => $value) {
            $keyStr = (string) $key;
            $lowerKey = strtolower($keyStr);

            if (is_array($value)) {
                $masked[$key] = $this->maskSettingsArray($value);

                continue;
            }

            if (is_string($value) && str_contains($lowerKey, 'webhook')) {
                $masked[$key] = $this->maskWebhookUrl($value);

                continue;
            }

            if (is_string($value) && $this->isSensitiveKey($lowerKey)) {
                $masked[$key] = $this->maskSecret($value);

                continue;
            }

            $masked[$key] = $value;
        }

        return $masked;
    }

    private function isSensitiveKey(string $lowerKey): bool
    {
        foreach (['secret', 'token', 'password', 'api_key', 'private_key'] as $needle) {
            if (str_contains($lowerKey, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function maskWebhookUrl(string $url): string
    {
        $masked = preg_replace_callback(
            '/([?&](?:access_token|token|secret|sign|key)=)([^&]+)/i',
            fn (array $matches): string => $matches[1].$this->maskSecret($matches[2]),
            $url,
        );

        return is_string($masked) ? $masked : $this->maskSecret($url);
    }

    private function maskSecret(string $value): string
    {
        $length = strlen($value);

        if ($length === 0) {
            return '';
        }

        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        if ($length <= 8) {
            return substr($value, 0, 2).'****'.substr($value, -2);
        }

        return substr($value, 0, 4).'****'.substr($value, -4);
    }
}
