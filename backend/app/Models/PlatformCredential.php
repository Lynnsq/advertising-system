<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Throwable;

class PlatformCredential extends Model
{
    use BelongsToTenant, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'platform_id',
        'name',
        'auth_type',
        'credentials_encrypted',
        'status',
        'expires_at',
        'last_verified_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'credentials_encrypted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'platform_id' => 'integer',
            'credentials_encrypted' => 'encrypted:array',
            'expires_at' => 'datetime',
            'last_verified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<AdPlatform, $this>
     */
    public function platform(): BelongsTo
    {
        return $this->belongsTo(AdPlatform::class, 'platform_id');
    }

    /**
     * @return HasMany<AdAccount, $this>
     */
    public function adAccounts(): HasMany
    {
        return $this->hasMany(AdAccount::class, 'credential_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function maskedCredentials(): array
    {
        $credentials = $this->decryptedCredentialsSafely();

        if ($credentials === []) {
            return [];
        }

        return $this->maskArrayValues($credentials);
    }

    public function isValidForMockTest(): bool
    {
        if ($this->status !== 'active') {
            return false;
        }

        if ($this->expires_at !== null && $this->expires_at->isPast()) {
            return false;
        }

        $credentials = $this->decryptedCredentialsSafely();

        if ($credentials === []) {
            return false;
        }

        if ($this->auth_type === 'oauth2') {
            $clientId = $credentials['client_id'] ?? null;
            $clientSecret = $credentials['client_secret'] ?? null;

            if (! is_string($clientId) || trim($clientId) === '' || ! is_string($clientSecret) || trim($clientSecret) === '') {
                return false;
            }

            if (str_contains(strtolower($clientSecret), 'invalid') || str_contains(strtolower($clientId), 'invalid')) {
                return false;
            }

            return true;
        }

        foreach ($credentials as $value) {
            if (is_string($value) && trim($value) !== '' && ! str_contains(strtolower($value), 'invalid')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function decryptedCredentialsSafely(): array
    {
        try {
            $credentials = $this->credentials_encrypted;

            return is_array($credentials) ? $credentials : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string|int, mixed>  $values
     * @return array<string|int, mixed>
     */
    private function maskArrayValues(array $values): array
    {
        $result = [];

        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $result[$key] = $this->maskArrayValues($value);

                continue;
            }

            if (is_string($value)) {
                $result[$key] = $this->maskString($value);

                continue;
            }

            $result[$key] = '****';
        }

        return $result;
    }

    private function maskString(string $value): string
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
