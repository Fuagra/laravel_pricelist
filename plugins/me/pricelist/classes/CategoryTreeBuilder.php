<?php namespace Me\Pricelist\Classes;

use Lovata\Shopaholic\Models\Category;

/**
 * Отслеживает текущий раздел/подраздел при проходе по строкам файла
 * и находит/создаёт категории Shopaholic.
 */
class CategoryTreeBuilder
{
    protected bool $bDryRun;

    /** external_id текущего раздела — хранится всегда (даже в dry-run) для логики самодубля */
    protected ?string $sSectionExternalID = null;
    protected ?Category $obSection = null;
    protected ?Category $obSubsection = null;

    protected int $iFound = 0;
    protected int $iCreated = 0;

    public function __construct(bool $bDryRun = false)
    {
        $this->bDryRun = $bDryRun;
    }

    public function handleSection(string $sExternalID, string $sName): void
    {
        $this->sSectionExternalID = $sExternalID;
        $this->obSubsection = null;
        $this->obSection = $this->resolve($sExternalID, $sName, null);
    }

    public function handleSubsection(string $sTitle): void
    {
        // Строка повторяет раздел («04. NOVATRACK…» дважды подряд)
        // → подраздел не задан, товары идут прямо в раздел
        if ($sTitle === $this->sSectionExternalID) {
            $this->obSubsection = null;

            return;
        }

        $sExternalID = empty($this->sSectionExternalID)
            ? $sTitle
            : $this->sSectionExternalID.'|'.$sTitle;

        $this->obSubsection = $this->resolve($sExternalID, $sTitle, $this->obSection);
    }

    public function getCategoryId(): ?int
    {
        $obCategory = $this->obSubsection ?? $this->obSection;

        return $obCategory?->id;
    }

    public function getStats(): array
    {
        return ['found' => $this->iFound, 'created' => $this->iCreated];
    }

    protected function resolve(string $sExternalID, string $sName, ?Category $obParent): ?Category
    {
        if ($this->bDryRun) {
            return null;
        }

        $obCategory = Category::getByExternalID($sExternalID)->first();

        if (!empty($obCategory)) {
            $this->iFound++;
            // Перемещаем под текущего родителя, если структура в файле изменилась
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

        $this->iCreated++;

        return $obCategory;
    }
}
