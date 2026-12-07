<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\Servers\Pterodactyl\Data;

use Upmind\ProvisionBase\Provider\DataSet\DataSet;
use Upmind\ProvisionBase\Provider\DataSet\Rules;

/**
 * @property-read string $panel_url Pterodactyl panel base URL
 * @property-read string $application_api_key Pterodactyl Application API key
 * @property-read int $egg_id Pterodactyl egg ID to use for new servers
 * @property-read string $startup Startup command for the configured egg
 * @property-read string|null $environment Egg environment variables as a JSON object
 * @property-read string|null $sizes Resource presets keyed by Upmind size as a JSON object
 * @property-read int|null $database_limit Database limit per server
 * @property-read int|null $allocation_limit Allocation limit per server
 * @property-read int|null $backup_limit Backup limit per server
 */
class Configuration extends DataSet
{
    public static function rules(): Rules
    {
        return new Rules([
            'panel_url' => ['required', 'url', 'starts_with:https://'],
            'application_api_key' => ['required', 'string'],
            'egg_id' => ['required', 'integer', 'min:1'],
            'startup' => ['required', 'string'],
            'environment' => ['nullable', 'json'],
            'sizes' => ['nullable', 'json'],
            'database_limit' => ['nullable', 'integer', 'min:0'],
            'allocation_limit' => ['nullable', 'integer', 'min:0'],
            'backup_limit' => ['nullable', 'integer', 'min:0'],
        ]);
    }
}
