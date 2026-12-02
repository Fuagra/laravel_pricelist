<?php namespace Me\Pricelist\Classes;

use Lovata\Toolbox\Classes\Helper\PriceHelper;

/**
 * Чистый разбор строк прайса: без обращений к БД.
 * Вся логика распознавания формата файла живёт здесь.
 */
class PriceListParser
{
    // 0-based индексы колонок листа: A=Артикул, D=Номенклатура, H=Остаток, I..L=цены
    const COL_ARTICLE    = 0;
    const COL_NAME       = 3;
    const COL_QUANTITY   = 7;
    const COL_PRICE_OPT1 = 8;
    const COL_PRICE_OPT2 = 9;
    const COL_PRICE_OPT3 = 10;
    const COL_PRICE_RRC  = 11;

    /**
     * Разобрать строку листа.
     * Возвращает массив с ключом type = empty|section|subsection|product и полями по типу.
     */
    public function parseRow(array $arRow): array
    {
        $arResult = [
            'article' => trim((string) ($arRow[self::COL_ARTICLE] ?? '')),
            'name'    => trim((string) ($arRow[self::COL_NAME] ?? '')),
        ];

        if ($arResult['article'] === '' && $arResult['name'] === '') {
            $arResult['type'] = 'empty';

            return $arResult;
        }

        // Строка-категория: колонка номенклатуры пуста
        if ($arResult['name'] === '') {
            if (preg_match('/^\d+\.\s*(.+)$/u', $arResult['article'], $arMatch)) {
                $arResult['type']        = 'section';
                $arResult['external_id'] = $arResult['article']; // «01. Зимние товары» целиком
                $arResult['name']        = trim($arMatch[1]);    // чистое имя без номера
            } else {
                $arResult['type'] = 'subsection';
                // external_id подраздела собирает CategoryTreeBuilder — нужен контекст раздела
            }

            return $arResult;
        }

        $arResult['type']     = 'product';
        $arResult['quantity'] = $this->parseQuantity($arRow[self::COL_QUANTITY] ?? null);
        $arResult['prices']   = [
            'opt1' => $this->parsePrice($arRow[self::COL_PRICE_OPT1] ?? null),
            'opt2' => $this->parsePrice($arRow[self::COL_PRICE_OPT2] ?? null),
            'opt3' => $this->parsePrice($arRow[self::COL_PRICE_OPT3] ?? null),
            'rrc'  => $this->parsePrice($arRow[self::COL_PRICE_RRC] ?? null),
        ];

        return $arResult;
    }

    /** «Более 10» → 10; «7» → 7; мусор → 0 */
    public function parseQuantity($sValue): int
    {
        $sValue = trim((string) $sValue);
        if (preg_match('/более\s*(\d+)/iu', $sValue, $arMatch)) {
            return (int) $arMatch[1];
        }

        return (int) $sValue;
    }

    /** Валидация цены: число/строка-число → float >= 0; иначе null */
    public function parsePrice($sValue): ?float
    {
        if ($sValue === null || $sValue === '') {
            return null;
        }

        $fPrice = is_numeric($sValue) ? (float) $sValue : PriceHelper::toFloat($sValue);

        return is_float($fPrice) && $fPrice >= 0 ? $fPrice : null;
    }
}
