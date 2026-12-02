<?php namespace Me\Pricelist\Classes;

use Illuminate\Support\Facades\DB;
use Lovata\Shopaholic\Models\Offer;
use Lovata\Shopaholic\Models\Price;
use Lovata\Shopaholic\Models\Product;

/**
 * Создание/обновление товара и его оффера по разобранной строке прайса.
 * Идемпотентен: повторный прогон обновляет, а не дублирует (поиск по external_id).
 *
 * Оптимизации:
 * - снимок существующих id/значений в память (нет запросов на поиск и сравнение);
 * - транзакция на товар (SQLite fsync один раз на товар);
 * - товары без изменений не перезаписываются вообще (skip) —
 *   повторный прогон без изменений прайса занимает секунды и не дёргает кэши Shopaholic.
 */
class ProductImporter
{
	protected array $arPriceTypeMap;
	protected bool $bDryRun;

	protected int $iCreated = 0;
	protected int $iUpdated = 0;
	protected int $iSkipped = 0;

	/** @var array Снимок БД: external_id => [...] */
	protected array $arProductMap = []; // article => [id, name, category_id, trashed]
	protected array $arOfferMap = [];   // article => [id, quantity, trashed]
	protected array $arPriceMap = [];   // "offerId|typeKey" => float, typeKey '0' = основная цена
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

		if (!$bIsNew && $this->isUnchanged($sArticle, $arParsed, $iCategoryID)) {
			$this->iSkipped++;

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
		return [
			'created' => $this->iCreated,
			'updated' => $this->iUpdated,
			'skipped' => $this->iSkipped,
		];
	}

	// ──────────────────────────────────────────────
	//  Сравнение со снимком БД
	// ──────────────────────────────────────────────

	protected function isUnchanged(string $sArticle, array $arParsed, ?int $iCategoryID): bool
	{
		$arProduct = $this->arProductMap[$sArticle] ?? null;
		$arOffer = $this->arOfferMap[$sArticle] ?? null;

		// Удалённые (trashed) считаем изменёнными — чтобы их восстановить и записать
		if (empty($arProduct) || $arProduct['trashed'] || empty($arOffer) || $arOffer['trashed']) {
			return false;
		}

		if ($arProduct['name'] !== $arParsed['name']
			|| (int) $arProduct['category_id'] !== (int) $iCategoryID) {
			return false;
		}

		if ((int) $arOffer['quantity'] !== (int) $arParsed['quantity']) {
			return false;
		}

		foreach ($this->buildPriceList($arParsed['prices']) as $iTypeID => $arPrice) {
			$sKey = $arOffer['id'].'|'.($iTypeID ?: '0');
			$fCurrent = $this->arPriceMap[$sKey] ?? null;
			// Допуск на округление копеек при сравнении float
			if ($fCurrent === null || abs($fCurrent - (float) $arPrice['price']) > 0.004) {
				return false;
			}
		}

		return true;
	}

	// ──────────────────────────────────────────────
	//  Запись
	// ──────────────────────────────────────────────

	protected function upsertProduct(array $arParsed, ?int $iCategoryID, string $sArticle): Product
	{
		$iProductID = $this->arProductMap[$sArticle]['id'] ?? null;

		if (empty($iProductID)) {
			$obProduct = new Product();
			$obProduct->external_id = $sArticle;
		} else {
			$obProduct = Product::withTrashed()->find($iProductID);
			if ($obProduct->trashed()) {
				$obProduct->restore();
			}
		}

		$obProduct->name = $arParsed['name'];
		$obProduct->category_id = $iCategoryID;
		$obProduct->active = true;
		$obProduct->save();

		$this->arProductMap[$sArticle] = [
			'id' => $obProduct->id,
			'name' => $arParsed['name'],
			'category_id' => $iCategoryID,
			'trashed' => false,
		];

		return $obProduct;
	}

	protected function upsertOffer(Product $obProduct, array $arParsed, string $sArticle): void
	{
		$iOfferID = $this->arOfferMap[$sArticle]['id'] ?? null;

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

		$obOffer->name = $arParsed['name'];
		$obOffer->active = true;
		$obOffer->quantity = $arParsed['quantity'];
		$obOffer->price_list = $this->buildPriceList($arParsed['prices']);
		$obOffer->save();

		$this->arOfferMap[$sArticle] = [
			'id' => $obOffer->id,
			'quantity' => $arParsed['quantity'],
			'trashed' => false,
		];

		foreach ($this->buildPriceList($arParsed['prices']) as $iTypeID => $arPrice) {
			$this->arPriceMap[$obOffer->id.'|'.($iTypeID ?: '0')] = (float) $arPrice['price'];
		}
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
	//  Снимок БД (один раз на прогон)
	// ──────────────────────────────────────────────

	protected function loadMapsOnce(): void
    {
        if ($this->bMapsLoaded) {
            return;
        }

        Product::withTrashed()
            ->whereNotNull('external_id')
            ->select('id', 'external_id', 'name', 'category_id', 'deleted_at')
            ->chunk(500, function ($obModels) {
                foreach ($obModels as $obModel) {
                    $this->arProductMap[$obModel->external_id] = [
                        'id'          => $obModel->id,
                        'name'        => $obModel->name,
                        'category_id' => $obModel->category_id,
                        'trashed'     => !is_null($obModel->deleted_at),
                    ];
                }
            });

        Offer::withTrashed()
            ->whereNotNull('external_id')
            ->select('id', 'external_id', 'quantity', 'deleted_at')
            ->chunk(500, function ($obModels) {
                foreach ($obModels as $obModel) {
                    $this->arOfferMap[$obModel->external_id] = [
                        'id'       => $obModel->id,
                        'quantity' => $obModel->quantity,
                        'trashed'  => !is_null($obModel->deleted_at),
                    ];
                }
            });

        $arOfferIDs = array_column($this->arOfferMap, 'id');

        if (!empty($arOfferIDs)) {
            Price::whereIn('item_id', $arOfferIDs)
                ->select('item_id', 'price_type_id', 'price')
                ->chunk(1000, function ($obModels) {
                    foreach ($obModels as $obModel) {
                        $this->arPriceMap[$obModel->item_id.'|'.($obModel->price_type_id ?: '0')] = (float) $obModel->price;
                    }
                });
        }

        $this->bMapsLoaded = true;
    }
}