<?php namespace Me\Pricelist\Console;

use Illuminate\Console\Command;
use Lovata\Shopaholic\Models\Category;
use Lovata\Shopaholic\Models\Offer;
use Lovata\Shopaholic\Models\PriceType;
use Lovata\Shopaholic\Models\Product;
use Lovata\Toolbox\Classes\Helper\PriceHelper;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Facades\Excel;

class ImportPrice extends Command
{
    protected $signature = 'import:price
        {file : Путь к xlsx-файлу прайса}
        {--dry-run : Только разбор и сводка, без записи в БД}';

    protected $description = 'Импорт прайс-листа (xlsx) в каталог Shopaholic';

    // 0-based индексы колонок листа: A=Артикул, D=Номенклатура, H=Остаток, I..L=цены
    const COL_ARTICLE    = 0;
    const COL_NAME       = 3;
    const COL_QUANTITY   = 7;
    const COL_PRICE_OPT1 = 8;
    const COL_PRICE_OPT2 = 9;
    const COL_PRICE_OPT3 = 10;
    const COL_PRICE_RRC  = 11;

    /** @var array Статистика: создано / обновлено / ошибок */
    protected array $arStats = ['created' => 0, 'updated' => 0, 'errors' => 0];

    /** @var string[] Ошибки по строкам */
    protected array $arErrors = [];

    /** @var array Карта типов цен: opt1/opt2/opt3 => id */
    protected array $arPriceTypeMap = [];

    protected ?Category $obCurrentSection = null;
    protected ?Category $obCurrentSubsection = null;

    public function handle(): int
    {
        $sFile = (string) $this->argument('file');
        if (!file_exists($sFile)) {
            $this->error('Файл не найден: '.$sFile);
            return 1;
        }

        if (!$this->loadPriceTypes()) {
            return 1;
        }

        $arRows = $this->readRows($sFile);
        $this->info('Строк в файле: '.count($arRows));

        foreach ($arRows as $iRowNum => $arRow) {
            if ($iRowNum === 0) {
                continue; // шапка
            }
            try {
                $this->processRow($iRowNum + 1, $arRow);
            } catch (\Throwable $obException) {
                $this->arStats['errors']++;
                $this->arErrors[] = "Строка ".($iRowNum + 1).": ".$obException->getMessage();
            }
        }

        $this->printSummary();

        if (!$this->option('dry-run') && $this->arStats['errors'] > 0) {
            trace_log('[Me.Pricelist] import:price ошибки:', $this->arErrors);
        }

        return $this->arStats['errors'] > 0 ? 2 : 0;
    }

    // ──────────────────────────────────────────────
    //  Подготовка
    // ──────────────────────────────────────────────

    protected function loadPriceTypes(): bool
    {
        foreach (['opt1', 'opt2', 'opt3'] as $sCode) {
            $obPriceType = PriceType::getByCode($sCode)->first();
            if (empty($obPriceType)) {
                $this->error("Тип цены «{$sCode}» не найден. Прогони сидер: php artisan october:migrate");
                return false;
            }
            $this->arPriceTypeMap[$sCode] = $obPriceType->id;
        }

        return true;
    }

    protected function readRows(string $sFile): array
    {
        $obImport = new class implements ToArray {
            public array $arRows = [];
            public function array(array $arArray): void
            {
                $this->arRows = $arArray;
            }
            public function sheet(): int
            {
                return 0;
            }
        };

        $arSheets = Excel::toArray($obImport, $sFile);

        return $obImport->arRows ?: ($arSheets[0] ?? []);
    }

    // ──────────────────────────────────────────────
    //  Разбор строки
    // ──────────────────────────────────────────────

    protected function processRow(int $iLine, array $arRow): void
    {
        $sArticle = trim((string) ($arRow[self::COL_ARTICLE] ?? ''));
        $sName    = trim((string) ($arRow[self::COL_NAME] ?? ''));

        // Пустая строка
        if ($sArticle === '' && $sName === '') {
            return;
        }

        // Строка-категория: артикул заполнен, номенклатура пуста
        if ($sName === '') {
            $this->processCategoryRow($sArticle);
            return;
        }

        // Строка-товар
        $this->processProductRow($iLine, $sArticle, $sName, $arRow);
    }

    protected function processCategoryRow(string $sTitle): void
    {
        $bDryRun = (bool) $this->option('dry-run');

        // «01. Зимние товары» → раздел верхнего уровня
        if (preg_match('/^\d+\.\s*(.+)$/u', $sTitle, $arMatch)) {
            $this->obCurrentSection    = $this->findOrCreateCategory($sTitle, trim($arMatch[1]), null);
            $this->obCurrentSubsection = null;
            return;
        }

        // Подраздел. Совпадает с именем раздела («04. NOVATRACK…» + «04. NOVATRACK…»)
        // → подраздел не задан, товары идут прямо в раздел.
        if (!empty($this->obCurrentSection) && $sTitle === $this->obCurrentSection->external_id) {
            $this->obCurrentSubsection = null;
            return;
        }

        $sExternalID = $this->obCurrentSection
            ? $this->obCurrentSection->external_id.'|'.$sTitle
            : $sTitle;

        $this->obCurrentSubsection = $this->findOrCreateCategory($sExternalID, $sTitle, $this->obCurrentSection);
    }

    protected function processProductRow(int $iLine, string $sArticle, string $sName, array $arRow): void
    {
        if ($sArticle === '') {
            throw new \RuntimeException("Пустой артикул у товара «{$sName}»");
        }

        $iCategoryID = $this->obCurrentSubsection->id ?? $this->obCurrentSection->id ?? null;

        $fOpt1 = $this->parsePrice($arRow[self::COL_PRICE_OPT1] ?? null);
        $fOpt2 = $this->parsePrice($arRow[self::COL_PRICE_OPT2] ?? null);
        $fOpt3 = $this->parsePrice($arRow[self::COL_PRICE_OPT3] ?? null);
        $fRRC  = $this->parsePrice($arRow[self::COL_PRICE_RRC] ?? null);

        // РРЦ строго: пусто → основная цена = 0 (цена не задана)
        $fRRC = $fRRC ?? 0.0;

        $iQuantity = $this->parseQuantity($arRow[self::COL_QUANTITY] ?? null);

        $arPriceList = [
            0 => ['price' => $fRRC],
            $this->arPriceTypeMap['opt1'] => ['price' => $fOpt1 ?? 0.0],
            $this->arPriceTypeMap['opt2'] => ['price' => $fOpt2 ?? 0.0],
            $this->arPriceTypeMap['opt3'] => ['price' => $fOpt3 ?? 0.0],
        ];

        if ($this->option('dry-run')) {
            return; // в сухом прогоне сводку по категориям/товарам смотрим в разборе выше
        }

        $obProduct = Product::withTrashed()->getByExternalID($sArticle)->first();

        if (empty($obProduct)) {
            $obProduct = new Product();
            $obProduct->external_id = $sArticle;
            $bIsNew = true;
        } else {
            if ($obProduct->trashed()) {
                $obProduct->restore();
            }
            $bIsNew = false;
        }

        $obProduct->name = $sName;
        $obProduct->category_id = $iCategoryID;
        $obProduct->active = true;
        $obProduct->save();

        $this->saveOffer($obProduct, $sArticle, $sName, $iQuantity, $arPriceList);

        $bIsNew ? $this->arStats['created']++ : $this->arStats['updated']++;
    }

    protected function saveOffer(Product $obProduct, string $sArticle, string $sName, int $iQuantity, array $arPriceList): void
    {
        $obOffer = Offer::withTrashed()->getByProduct($obProduct->id)->getByExternalID($sArticle)->first();

        if (empty($obOffer)) {
            $obOffer = new Offer();
            $obOffer->external_id = $sArticle;
            $obOffer->product_id  = $obProduct->id;
            $obOffer->name        = $sName;
        } else {
            if ($obOffer->trashed()) {
                $obOffer->restore();
            }
            $obOffer->name = $sName;
        }

        $obOffer->quantity  = $iQuantity;
        $obOffer->price_list = $arPriceList;
        $obOffer->active    = true;
        $obOffer->save();
    }

    // ──────────────────────────────────────────────
    //  Категории
    // ──────────────────────────────────────────────

    protected function findOrCreateCategory(string $sExternalID, string $sName, ?Category $obParent): Category
    {
        $obCategory = Category::getByExternalID($sExternalID)->first();

        if (!empty($obCategory)) {
            // Перемещаем под текущего родителя, если структура изменилась
            if ((int) $obCategory->parent_id !== (int) ($obParent->id ?? 0)) {
                $obCategory->parent_id = $obParent?->id;
                $obCategory->save();
            }
            return $obCategory;
        }

        $obCategory = new Category();
        $obCategory->external_id = $sExternalID;
        $obCategory->name        = $sName;
        $obCategory->active      = true;
        $obCategory->parent_id   = $obParent?->id;
        $obCategory->save();

        return $obCategory;
    }

    // ──────────────────────────────────────────────
    //  Парсеры значений
    // ──────────────────────────────────────────────

    /** «Более 10» → 10; «7» → 7; мусор → 0 */
    protected function parseQuantity($sValue): int
    {
        $sValue = trim((string) $sValue);
        if (preg_match('/более\s*(\d+)/iu', $sValue, $arMatch)) {
            return (int) $arMatch[1];
        }

        return (int) $sValue;
    }

    /** Валидация цены: число/строка-число → float >= 0; иначе null */
    protected function parsePrice($sValue): ?float
    {
        if ($sValue === null || $sValue === '') {
            return null;
        }

        $fPrice = is_numeric($sValue) ? (float) $sValue : PriceHelper::toFloat($sValue);

        return is_float($fPrice) && $fPrice >= 0 ? $fPrice : null;
    }

    // ──────────────────────────────────────────────
    //  Итоги
    // ──────────────────────────────────────────────

    protected function printSummary(): void
    {
        $this->newLine();
        $this->info("Создано товаров:  {$this->arStats['created']}");
        $this->info("Обновлено товаров: {$this->arStats['updated']}");
        $this->info("Ошибок:            {$this->arStats['errors']}");

        foreach (array_slice($this->arErrors, 0, 20) as $sError) {
            $this->warn($sError);
        }
        if (count($this->arErrors) > 20) {
            $this->warn('… и ещё '.(count($this->arErrors) - 20).' ошибок (в логе)');
        }
    }
}