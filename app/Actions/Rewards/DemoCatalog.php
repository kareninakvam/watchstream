<?php

namespace App\Actions\Rewards;

use App\Models\Reward;
use Illuminate\Support\Collection;

final class DemoCatalog
{
    private const ITEMS = [
        'demo-moon' => ['Moon badge', 'A crescent next to your chat name.', 10, 12],
        'demo-track' => ['Song request', 'Pick a track for the next set.', 20, 5],
        'demo-cat' => ['Luna plush', 'A limited-edition virtual cat plush.', 30, 1],
    ];

    public function rewards(): Collection
    {
        $items = Reward::whereIn('sku', array_keys(self::ITEMS))->get()->keyBy('sku');

        return collect(self::ITEMS)->map(function ($item, $sku) use ($items) {
            [$title, $description, $price, $stock] = $item;

            return $items->get($sku) ?? Reward::firstOrCreate(['sku' => $sku], [
                'title' => $title, 'description' => $description, 'price' => $price,
                'stock' => $stock, 'is_active' => true, 'conditions' => 'Simulation only. No real delivery.',
            ]);
        });
    }

    public function restock(): void
    {
        foreach ($this->rewards() as $sku => $reward) {
            $reward->update(['stock' => self::ITEMS[$sku][3]]);
        }
    }
}
