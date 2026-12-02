<?php namespace Me\Pricelist\Console;

use Illuminate\Console\Command;
use Lovata\Shopaholic\Models\PriceType;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Facades\Excel;
use Me\Pricelist\Classes\CategoryTreeBuilder;
use Me\Pricelist\Classes\PriceListParser;
use Me\Pricelist\Classes\ProductImporter;

/**
 * Импорт прайс-листа (xlsx) в каталог Shopaholic.
 *
 * Команду создали через `php artisan create:command`,
 * зарегистрировали в Plugin.php через registerConsoleCommand.
 *
 * Логика разнесена по классам в plugins/me/pricelist/classes/:
 * - PriceListParser      — чистый разбор строк файла (без БД)
 * - CategoryTreeBuilder  — разделы/подразделы → категории Shopaholic
 * - ProductImporter      — товар + оффер + цены
 */
class ImportPrice extends Command
{
    protected $signature = 'import:price
        {file : Путь к xlsx-файлу прайса}
        {--dry-run : Только разбор и сводка, без записи в БД}';

    protected $description = 'Импорт прайс-листа (xlsx) в каталог Shopaholic';

    /** @var string[] Ошибки по строкам */
    protected array $arErrors = [];

    public function handle(): int
    {
        $sFile = (string) $this->argument('file');
        if (!file_exists($sFile)) {
            $this->error('Файл не найден: '.$sFile);

            return 1;
        }

        $arPriceTypeMap = $this->loadPriceTypeMap();
        if (empty($arPriceTypeMap)) {
            return 1;
        }

        $bDryRun = (bool) $this->option('dry-run');

        $obParser          = new PriceListParser();
        $obCategoryTree    = new CategoryTreeBuilder($bDryRun);
        $obProductImporter = new ProductImporter($arPriceTypeMap, $bDryRun);

        $fStartedAt = microtime(true);
        $arRows = $this->readRows($sFile);

        $obProgressBar = $this->output->createProgressBar(count($arRows));
        $obProgressBar->start();

        $iRowCount = 0;
        foreach ($arRows as $iRowNum => $arRow) {
            if ($iRowNum === 0) {
                continue; // шапка
            }
            $iRowCount++;
			$obProgressBar->advance();

            $arParsed = $obParser->parseRow($arRow);

            try {
                switch ($arParsed['type']) {
                    case 'section':
                        $obCategoryTree->handleSection($arParsed['external_id'], $arParsed['name']);
                        break;
                    case 'subsection':
                        $obCategoryTree->handleSubsection($arParsed['article']);
                        break;
                    case 'product':
                        $obProductImporter->import($arParsed, $obCategoryTree->getCategoryId());
                        break;
                }
            } catch (\Throwable $obException) {
                $this->arErrors[] = 'Строка '.($iRowNum + 1).': '.$obException->getMessage();
            }
        }

        $obProgressBar->finish();
        $this->newLine();

        $fElapsed = microtime(true) - $fStartedAt;

        $this->printSummary(
            $iRowCount,
            $obCategoryTree->getStats(),
            $obProductImporter->getStats(),
            $fElapsed
        );

        trace_log(sprintf(
            '[Me.Pricelist] import:price (%s): строк %d, товаров создано %d, обновлено %d, ошибок %d, категорий создано %d, время %.1f сек',
            $bDryRun ? 'dry-run' : 'import',
            $iRowCount,
            $obProductImporter->getStats()['created'],
            $obProductImporter->getStats()['updated'],
            count($this->arErrors),
            $obCategoryTree->getStats()['created'],
            $fElapsed
        ));

        if (!$bDryRun && !empty($this->arErrors)) {
            trace_log('[Me.Pricelist] import:price ошибки:', $this->arErrors);
        }

        return empty($this->arErrors) ? 0 : 2;
    }

    // ──────────────────────────────────────────────
    //  Подготовка
    // ──────────────────────────────────────────────

    /** @return array Карта opt1/opt2/opt3 => id; пустой массив при ошибке */
    protected function loadPriceTypeMap(): array
    {
        $arMap = [];
        foreach (['opt1', 'opt2', 'opt3'] as $sCode) {
            $obPriceType = PriceType::getByCode($sCode)->first();
            if (empty($obPriceType)) {
                $this->error("Тип цены «{$sCode}» не найден. Прогони сидер: php artisan october:migrate");

                return [];
            }
            $arMap[$sCode] = $obPriceType->id;
        }

        return $arMap;
    }

    protected function readRows(string $sFile): array
    {
        $arSheets = Excel::toArray(new class implements ToArray {
            public function array(array $arArray): void {}
        }, $sFile);

        return $arSheets[0] ?? [];
    }

    // ──────────────────────────────────────────────
    //  Итоги
    // ──────────────────────────────────────────────

    protected function printSummary(int $iRowCount, array $arCategoryStats, array $arProductStats, float $fElapsed): void
    {
        $this->newLine();
        $this->info('Обработано строк:  '.$iRowCount);
        $this->info("Категории: найдено {$arCategoryStats['found']}, создано {$arCategoryStats['created']}");
        $this->info("Товары: создано {$arProductStats['created']}, обновлено {$arProductStats['updated']}");
        $this->info('Ошибок: '.count($this->arErrors));
        $this->info('Время выполнения: '.round($fElapsed, 1).' сек');

        foreach (array_slice($this->arErrors, 0, 20) as $sError) {
            $this->warn($sError);
        }
        if (count($this->arErrors) > 20) {
            $this->warn('… и ещё '.(count($this->arErrors) - 20).' ошибок (в логе)');
        }
    }
}
