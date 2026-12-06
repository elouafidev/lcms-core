<?php

declare(strict_types=1);

namespace Core\PluginRegistry\Models;

use Core\Contracts\PluginInterface;
use Core\Contracts\PluginManifestInterface;
use Core\Lifecycle\PluginState;
use Core\PluginDiscovery\DTO\PluginManifest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $name
 * @property string $version
 * @property PluginState $state
 * @property bool $is_active
 * @property array<string, mixed> $manifest
 * @property string|null $error_message
 * @property string|null $path
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<PluginRecord> query()
 * @method static PluginRecord|null find(string $id)
 */
class PluginRecord extends Model implements PluginInterface
{
    protected $table = 'cms_plugins';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'name',
        'version',
        'state',
        'is_active',
        'manifest',
        'error_message',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'state' => PluginState::class,
        'is_active' => 'boolean',
        'manifest' => 'array',
    ];

    public function getManifest(): PluginManifestInterface
    {
        return PluginManifest::fromArray($this->manifest, $this->id, $this->name, $this->version);
    }

    public function getPath(): string
    {
        return (string) config('cms.plugins.path', base_path('Plugins')).'/'.$this->id;
    }

    public function getState(): string
    {
        return $this->state->value;
    }

    public function isActive(): bool
    {
        return $this->is_active;
    }
}
