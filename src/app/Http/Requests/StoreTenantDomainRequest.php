<?php

/*
 * Validates a domain submitted by a tenant.
 *
 * This is the first gate in the flow. Each rejection explains what to type
 * instead, because the person reading it is usually not a DNS expert.
 */

namespace App\Http\Requests;

use App\Models\TenantDomain;
use App\Support\Hostname;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreTenantDomainRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', TenantDomain::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('domain'))) {
            $this->merge(['domain' => Hostname::normalize($this->input('domain'))]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'domain' => [
                'bail',
                'required',
                'string',
                'max:253',
                $this->isABareHostname(...),
                $this->isNotAPlatformDomain(...),
                $this->isNotClaimedByAnotherTenant(...),
            ],
        ];
    }

    private function isABareHostname(string $attribute, mixed $value, Closure $fail): void
    {
        if (strpbrk($value, ':/?#@') !== false) {
            $fail('Enter only the domain, without http:// or a path. For example: tenant-domain.example');

            return;
        }

        if (! Hostname::isValid($value)) {
            $fail('Enter a valid domain. For example: tenant-domain.example');
        }
    }

    private function isNotAPlatformDomain(string $attribute, mixed $value, Closure $fail): void
    {
        // Covers the platform's root domain and everything under it.
        if (Hostname::isSameOrUnder($value, config('custom-domains.platform_domain'))) {
            $fail('This domain belongs to the platform. Enter a domain that you own.');
        }
    }

    private function isNotClaimedByAnotherTenant(string $attribute, mixed $value, Closure $fail): void
    {
        $claim = TenantDomain::query()->where('domain', $value)->first();

        $isOurs = $claim !== null && (string) $claim->tenant_id === (string) $this->user()->tenant_id;

        if ($claim === null || $isOurs) {
            return;
        }

        // A failed claim that never proved ownership does not block anyone.
        $isAbandoned = TenantDomain::query()->whereKey($claim->getKey())->abandoned()->exists();

        if (! $isAbandoned) {
            // Deliberately vague: do not reveal that another customer has it.
            $fail('This domain cannot be added. Contact support if you own it.');
        }
    }
}
