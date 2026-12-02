<?php namespace Me\Pricelist\Updates;

use Lovata\Shopaholic\Models\PriceType;
use October\Rain\Database\Updates\Seeder;

class SeedPriceTypes extends Seeder
{
    /** Типы цен из прайса. external_id = устойчивая связка с колонкой Excel */
    protected array $arPriceTypes = [
        ['external_id' => 'opt1', 'code' => 'opt1', 'name' => 'Цена Опт 1, руб.'],
        ['external_id' => 'opt2', 'code' => 'opt2', 'name' => 'Цена Опт 2, руб.'],
        ['external_id' => 'opt3', 'code' => 'opt3', 'name' => 'Цена Опт 3, руб.'],
    ];

    public function run(): void
    {
        foreach ($this->arPriceTypes as $arData) {
            // Идемпотентность по external_id (скоуп из трейта ExternalIDField).
            // withTrashed() — у PriceType есть SoftDelete, иначе повторный
            // october:up упадёт на уникальности code, если тип когда-то удалили.
            $obPriceType = PriceType::withTrashed()->getByExternalID($arData['external_id'])->first();

            if (!empty($obPriceType)) {
                $obPriceType->restore();
                $obPriceType->name = $arData['name'];
                $obPriceType->code = $arData['code'];
                $obPriceType->active = true;
                $obPriceType->save();
                continue;
            }

            PriceType::create(array_merge($arData, ['active' => true]));
        }
    }
}