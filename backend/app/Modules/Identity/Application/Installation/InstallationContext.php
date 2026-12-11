<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Installation;

/**
 * Single-installation context.
 *
 * tenant_id is a temporary compatibility token for legacy repositories while
 * their tenant columns are removed in the subsequent single-site conversion.
 * It is not a tenant identifier and is never resolved from persisted data.
 */
final readonly class InstallationContext
{
    /** Stable key of this isolated installation. */
    public string $installationKey;

    /** @deprecated Compatibility for legacy persistence contracts only. */
    public string $tenant_id;

    public string $name;

    public string $status;

    public function __construct(public int $owner_user_id)
    {
        $this->installationKey = 'primary';
        $this->tenant_id = $this->installationKey;
        $this->name = 'Primary installation';
        $this->status = 'active';
    }
}
