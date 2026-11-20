<?php

namespace Rishadblack\SyllooPosCore\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Rishadblack\SyllooPosCore\Support\KitchenStations;

/**
 * A restaurant's kitchen station of this till's outlet, pulled from the ERP (erp: PosKitchenStation,
 * ../sylloo-erp-docs/pos/receipt-design.md): its name, whether it cooks what no other station takes, its order and the
 * categories it cooks. Nothing is typed in here; the printer of each station is this till's own
 * ({@see KitchenStations}).
 *
 * @property string $id
 * @property string $name
 * @property bool $default
 * @property int $sort
 * @property list<string>|null $category_ids
 */
class KitchenStation extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'default' => 'boolean',
            'sort' => 'integer',
            'category_ids' => 'array',
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('kitchen_stations.sort')->orderBy('kitchen_stations.name');
    }
}
