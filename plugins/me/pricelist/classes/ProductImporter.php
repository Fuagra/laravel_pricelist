<?php namespace Me\Pricelist\Classes;

use Illuminate\Support\Facades\DB;
use Lovata\Shopaholic\Models\Offer;
use Lovata\Shopaholic\Models\Product;

/**
 * Создание/обновление товара и его оффера по разобранной строке прайса.
 * Идемпотентен: повторный прогон обновляет, а не дублирует (поиск по external_id).
 *
 * Оптимизации: карты существующих id в памяти (нет запроса на поиск),
 * транзакция на товар (SQLite fsync один раз на товар, а не на каждый INSERT).
 */
class ProductImporter
{
    protected array $arPriceTypeMap;
    protected bool $bDryRun;

    protected int $iCreated = 0;
    protected int $iUpdated = 0;

    /** @var array Карты external_id => id, грузятся один раз */
    protected array $arProductMap = [];
    protected array $arOfferMap = [];
    protected bool $bMapsLoaded = false;

    public function __construct(array $arPriceTypeMap, bool $bDryRun = false)
    {
        $this->arPriceTypeMap = $arPriceTypeMap;
        $this->bDryRun = $bDryRun;
    }

    /** @throws \RuntimeException */
    public function import(array $arParsed, ?int $iCategoryID): void
    {
        if ($arParsed['article'] === '') {
            throw new \RuntimeException("Пустой артикул у товара «{$arParsed['name']}»");
        }

        $this->loadMapsOnce();

        $sArticle = $arParsed['article'];
        $bIsNew = !isset($this->arProductMap[$sArticle]);

        if ($this->bDryRun) {
            $bIsNew ? $this->iCreated++ : $this->iUpdated++;

            return;
        }

        DB::transaction(function () use ($arParsed, $iCategoryID, $sArticle) {
            $obProduct = $this->upsertProduct($arParsed, $iCategoryID, $sArticle);
            $this->upsertOffer($obProduct, $arParsed, $sArticle);
        });

        $bIsNew ? $this->iCreated++ : $this->iUpdated++;
    }

    public function getStats(): array
    {
        return ['created' => $this->iCreated, 'updated' => $this->iUpdated];
    }

    // ──────────────────────────────────────────────
    //  Запись
    // ──────────────────────────────────────────────

    protected function upsertProduct(array $arParsed, ?int $iCategoryID, string $sArticle): Product
    {
        $iProductID = $this->arProductMap[$sArticle] ?? null;

        if (empty($iProductID)) {
            $obProduct = new Product();
            $obProduct->external_id = $sArticle;
        } else {
            $obProduct = Product::withTrashed()->find($iProductID);
            if ($obProduct->trashed()) {
                $obProduct->restore();
            }
        }

        $obProduct->name        = $arParsed['name'];
        $obProduct->category_id = $iCategoryID;
        $obProduct->active      = true;
        $obProduct->save();

        $this->arProductMap[$sArticle] = $obProduct->id;

        return $obProduct;
    }

    protected function upsertOffer(Product $obProduct, array $arParsed, string $sArticle): void
    {
        $iOfferID = $this->arOfferMap[$sArticle] ?? null;

        if (empty($iOfferID)) {
            $obOffer = new Offer();
            $obOffer->external_id = $sArticle;
            $obOffer->product_id  = $obProduct->id;
        } else {
            $obOffer = Offer::withTrashed()->find($iOfferID);
            if ($obOffer->trashed()) {
                $obOffer->restore();
            }
        }

        $obOffer->name       = $arParsed['name'];
        $obOffer->active     = true;
        $obOffer->quantity   = $arParsed['quantity'];
        $obOffer->price_list = $this->buildPriceList($arParsed['prices']);
        $obOffer->save();

        $this->arOfferMap[$sArticle] = $obOffer->id;
    }

    /**
     * РРЦ → основная цена (ключ 0), строго: пусто → 0 (цена не задана).
     * Опт 1/2/3 → дополнительные цены по id типов цен из сидера.
     */
    protected function buildPriceList(array $arPrices): array
    {
        return [
            0 => ['price' => $arPrices['rrc'] ?? 0.0],
            $this->arPriceTypeMap['opt1'] => ['price' => $arPrices['opt1'] ?? 0.0],
            $this->arPriceTypeMap['opt2'] => ['price' => $arPrices['opt2'] ?? 0.0],
            $this->arPriceTypeMap['opt3'] => ['price' => $arPrices['opt3'] ?? 0.0],
        ];
    }

    // ──────────────────────────────────────────────
    //  Кэш-карты
    // ──────────────────────────────────────────────

    /** Одна пара запросов на весь импорт вместо двух на товар */
    protected function loadMapsOnce(): void
    {
        if ($this->bMapsLoaded) {
            return;
        }

        $this->arProductMap = Product::withTrashed()->pluck('id', 'external_id')->all();
        $this->arOfferMap   = Offer::withTrashed()->pluck('id', 'external_id')->all();
        $this->bMapsLoaded  = true;
    }
}