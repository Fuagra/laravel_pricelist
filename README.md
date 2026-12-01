# Импорт прайс-листа Excel в OctoberCMS + Shopaholic

Artisan-команда `import:price` загружает прайс-лист (.xlsx) в каталог Shopaholic.

## Установка
1. `composer install`
2. Настроить `.env` (SQLite: создать storage/database/database.sqlite, DB_CONNECTION=sqlite)
3. `php artisan key:generate`
4. `php artisan october:migrate`
5. `php artisan october:passwd ...` (создать админа)
6. `php artisan serve` → http://localhost:8000/admin

## Использование
`php artisan import:price price.xlsx`

## Использование ИИ 
Промпты, которые использовались:
1. 


## Трекинг времени
| Этап | Время |
|---|---|
| Развёртывание OctoberCMS + Shopaholic | ___ мин |
| Создание плагина и команды импорта | ___ мин |
| ... | ___ мин |