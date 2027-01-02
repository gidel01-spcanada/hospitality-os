<?php

namespace App\Support;

/**
 * Per-request tenant context. Empty outside an authenticated admin/staff session,
 * so public/guest queries never pick up a tenant filter.
 */
class CurrentTenant
{
    private ?int $tenantId = null;
    private bool $fallback = false;

    public function id(): ?int
    {
        return $this->tenantId;
    }

    public function set(?int $tenantId, bool $fallback = false): void
    {
        $this->tenantId = $tenantId;
        $this->fallback = $fallback;
    }

    public function isFallback(): bool
    {
        return $this->fallback;
    }

    public function clear(): void
    {
        $this->tenantId = null;
        $this->fallback = false;
    }
}
