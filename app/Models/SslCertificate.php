<?php

namespace App\Models;

use AcmePhp\Ssl\Exception\CertificateParsingException;
use App\Facades\LibrenmsConfig;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Jalle19\CertificateParser\Parser;
use Jalle19\CertificateParser\Provider\Exception\ProviderException;
use Jalle19\CertificateParser\Provider\StreamContext;
use Jalle19\CertificateParser\Provider\StreamSocketProvider;

/**
 * @property int|null $id
 * @property int|null $device_id
 * @property string $host
 * @property int $port
 * @property string|null $issuer
 * @property string|null $issuer_country
 * @property string|null $issuer_organization
 * @property string|null $subject
 * @property array|null $subject_alternative_names
 * @property string|null $serial_number
 * @property string|null $serial_number_hex
 * @property bool $self_signed
 * @property string|null $signature_algorithm
 * @property int|null $certificate_version
 * @property string|null $key_usage
 * @property string|null $extended_key_usage
 * @property string|null $basic_constraints
 * @property string|null $subject_key_identifier
 * @property string|null $authority_key_identifier
 * @property Carbon|null $valid_from
 * @property Carbon|null $valid_to
 * @property int|null $days_until_expiry
 * @property string|null $fingerprint
 * @property string|null $pem
 * @property Carbon|null $last_checked_at
 * @property bool $disabled
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read Device|null $device
 */
class SslCertificate extends BaseModel
{
    use SoftDeletes;

    protected $fillable = [
        'device_id',
        'host',
        'port',
        'issuer',
        'issuer_country',
        'issuer_organization',
        'subject',
        'subject_alternative_names',
        'serial_number',
        'serial_number_hex',
        'self_signed',
        'signature_algorithm',
        'certificate_version',
        'key_usage',
        'extended_key_usage',
        'basic_constraints',
        'subject_key_identifier',
        'authority_key_identifier',
        'valid_from',
        'valid_to',
        'days_until_expiry',
        'fingerprint',
        'pem',
        'last_checked_at',
        'disabled',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subject_alternative_names' => 'array',
            'valid_from' => 'datetime',
            'valid_to' => 'datetime',
            'last_checked_at' => 'datetime',
            'disabled' => 'boolean',
            'self_signed' => 'boolean',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'device_id', 'device_id');
    }

    /**
     * @param  Builder<SslCertificate>  $query
     * @return Builder<SslCertificate>
     */
    protected function scopeEnabled(Builder $query): Builder
    {
        return $query->where('disabled', false);
    }

    /**
     * @param  Builder<SslCertificate>  $query
     * @return Builder<SslCertificate>
     */
    protected function scopeDisabled(Builder $query): Builder
    {
        return $query->where('disabled', true);
    }

    /**
     * Certificates on devices the user can reach, and certificates not on a device, see applyAccessRule().
     *
     * @param  Builder<SslCertificate>  $query
     * @return Builder<SslCertificate>
     */
    protected function scopeHasAccess(Builder $query, User $user): Builder
    {
        return $this->applyAccessRule($query, $user, fn (Builder $query): Builder => \Permissions::canAccessAllDevices($user) ? $query : $query
            ->where(fn (Builder $query): Builder => $query->whereNull($this->qualifyColumn('device_id'))
                ->orWhereIntegerInRaw($this->qualifyColumn('device_id'), \Permissions::devicesForUser($user))));
    }

    public function isExpired(): bool
    {
        $validTo = $this->valid_to;

        return $validTo !== null && $validTo->isPast();
    }

    public function expiresWithinDays(int $days): bool
    {
        $validTo = $this->valid_to;

        return $validTo !== null && $validTo->lte(now()->addDays($days));
    }

    /**
     * Check whether the certificate is within the configured warning expiry window.
     */
    public function isWithinWarningWindow(): bool
    {
        $warning = (int) LibrenmsConfig::get('ssl_certificates.days_until_expiry_warning', 30);

        return $this->expiresWithinDays($warning);
    }

    /**
     * Get a formatted string of changes for tracked attributes.
     */
    public function getTrackedChanges(): string
    {
        $dirty = $this->getDirty();
        $parts = [];
        $fields = ['subject', 'issuer', 'valid_to', 'valid_from', 'fingerprint', 'days_until_expiry'];
        $warning = (int) LibrenmsConfig::get('ssl_certificates.days_until_expiry_warning', 30);
        $danger = (int) LibrenmsConfig::get('ssl_certificates.days_until_expiry_danger', 0);

        foreach ($fields as $field) {
            if (! array_key_exists($field, $dirty)) {
                continue;
            }
            if ($field === 'days_until_expiry') {
                $days = $this->getAttribute($field);
                $oldDays = $this->getOriginal($field);
                if (! is_int($days) || ! is_int($oldDays)) {
                    continue;
                }
                $crossedWarning = $oldDays > $warning && $this->isWithinWarningWindow();
                $crossedDanger = $oldDays > $danger && $days <= $danger;
                if (! $crossedWarning && ! $crossedDanger) {
                    continue;
                }
            }

            $o = $this->getOriginal($field);
            $n = $this->getAttribute($field);

            $oStr = $o instanceof \DateTimeInterface ? $o->format('Y-m-d H:i:s') : (string) $o;
            $nStr = $n instanceof \DateTimeInterface ? $n->format('Y-m-d H:i:s') : (string) $n;

            if ($oStr !== $nStr) {
                $parts[] = "{$field} ({$oStr} → {$nStr})";
            }
        }

        return implode(', ', $parts);
    }

    /**
     * Fetch certificate details from the host and port and update this model's attributes.
     *
     * @throws \Exception
     */
    public function updateFromHost(int $timeout = 10): void
    {
        $context = new StreamContext;
        $context->setVerifyPeerName(false);
        $provider = new StreamSocketProvider($this->host, $this->port, $timeout, $context);
        $parser = new Parser;

        try {
            $results = $parser->parse($provider);
        } catch (ProviderException|CertificateParsingException $e) {
            throw new \Exception("Failed to fetch certificate from $this->host:$this->port: {$e->getMessage()}", $e->getCode(), $e);
        }

        $cert = $results->getParsedCertificate();
        $raw = $results->getRawCertificate();
        $validFrom = method_exists($cert, 'getValidFrom') ? $cert->getValidFrom() : null;
        $validTo = $cert->getValidTo();

        $this->issuer = $cert->getIssuer();
        $this->issuer_country = $raw['issuer']['C'] ?? null;
        $this->issuer_organization = $raw['issuer']['O'] ?? null;
        $this->subject = $cert->getSubject();
        $this->subject_alternative_names = $cert->getSubjectAlternativeNames();
        $this->serial_number = method_exists($cert, 'getSerialNumber') ? $cert->getSerialNumber() : ($raw['serialNumber'] ?? null);
        $this->serial_number_hex = $raw['serialNumberHex'] ?? null;
        $this->self_signed = method_exists($cert, 'isSelfSigned') ? $cert->isSelfSigned() : (method_exists($cert, 'getSelfSigned') ? $cert->getSelfSigned() : false);
        $this->signature_algorithm = $raw['signatureTypeSN'] ?? $raw['signatureTypeLN'] ?? null;
        $this->certificate_version = isset($raw['version']) ? (int) $raw['version'] + 1 : null; // OpenSSL: 2 = X.509 v3

        $extensions = $raw['extensions'] ?? [];
        $this->key_usage = $extensions['keyUsage'] ?? null;
        $this->extended_key_usage = $extensions['extendedKeyUsage'] ?? null;
        $this->basic_constraints = $extensions['basicConstraints'] ?? null;
        $this->subject_key_identifier = $extensions['subjectKeyIdentifier'] ?? null;
        $this->authority_key_identifier = $extensions['authorityKeyIdentifier'] ?? null;

        $this->valid_from = $validFrom !== null ? Carbon::instance($validFrom) : null;
        $this->valid_to = Carbon::instance($validTo);
        $this->days_until_expiry = (int) round($this->valid_to->diffInSeconds(now()) / -86400);

        $this->fingerprint = $results->getFingerprint();
        $this->pem = $results->getPemString();
        $this->last_checked_at = now();
    }
}
