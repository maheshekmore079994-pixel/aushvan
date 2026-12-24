<?php

namespace App\Domain\Catalog;

use App\Actions\AddOpeningStock;
use App\Actions\SaveProduct;
use App\Domain\Shared\Money;
use App\Domain\Shared\ShopClock;
use App\Enums\Permission;
use App\Exceptions\BusinessRuleException;
use App\Models\Category;
use App\Models\DrugSchedule;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Products from a CSV file (PRODUCT_REQUIREMENTS C: import with template and dry run).
 *
 * The file has the columns of `template()`, in English, in any order; a column may be left out. Every row is
 * checked first (`check`), and the screen shows each row's problems before anything is written. `import` is
 * all or nothing: one transaction for the whole file, refused when any row still has a problem, so a half
 * imported file never exists. Names already in the shop are refused, never updated: the import adds products.
 */
final class ProductImporter
{
    public const MAX_ROWS = 2000;

    public const COLUMNS = [
        'Type', 'Name', 'Local name', 'Category', 'Brand', 'Manufacturer', 'Generic name', 'Strength', 'Schedule',
        'HSN', 'GST', 'Base unit', 'Pack unit', 'Pack size', 'MRP', 'Selling price', 'Minimum stock', 'Rack',
        'Barcodes', 'Opening qty', 'Opening cost', 'Batch no', 'Expiry',
    ];

    public const EXAMPLE_ROWS = [
        ['medical', 'Crocin 500 Tablet', 'क्रोसिन', 'Tablets & Capsules', 'Crocin', 'GSK', 'Paracetamol', '500 mg', 'NONE',
            '3004', 'GST 5%', 'TAB', 'STRIP', '10', '30.00', '30.00', '5', 'A1', '8900000000011', '20', '23.40', 'B123', '2028-05'],
        ['general', 'Parle-G 100g', 'पारले-जी', 'Snacks & Biscuits', 'Parle', 'Parle', '', '', '',
            '1905', 'GST 18%', 'PCS', '', '', '10.00', '10.00', '12', 'B2', '8901719100016', '48', '8.50', '', ''],
    ];

    public function __construct(private SaveProduct $saveProduct, private AddOpeningStock $openingStock) {}

    /**
     * Reads the file and checks every row. Nothing is written.
     *
     * @return array{rows: list<array{line: int, name: string, status: string, problems: list<string>}>, ok: int, errors: int}
     */
    public function check(User $user, string $csv): array
    {
        [$rows, $fileProblems] = $this->rows($csv);
        if ($fileProblems !== []) {
            return ['rows' => [['line' => 1, 'name' => '', 'status' => 'error', 'problems' => $fileProblems]], 'ok' => 0, 'errors' => 1];
        }

        $lookups = $this->lookups($user->store_id);
        $seenNames = [];
        $seenBarcodes = [];
        $out = [];
        $mayOpenStock = $user->can(Permission::STOCK_ADJUST);
        foreach ($rows as $line => $row) {
            $problems = [];
            $prepared = $this->prepare($row, $lookups, $problems, $seenNames, $seenBarcodes);
            if ($prepared !== null && $prepared['opening'] !== null && ! $mayOpenStock) {
                // The same permission the Opening stock screen needs: a file is not a way around it.
                $problems[] = 'Opening qty needs the stock-adjust permission. Leave it empty and add the stock from the product screen.';
            }
            $out[] = [
                'line' => $line,
                'name' => $row['Name'] ?? '',
                'status' => $problems === [] ? 'ok' : 'error',
                'problems' => $problems,
            ];
        }

        $errors = count(array_filter($out, fn ($r) => $r['status'] === 'error'));

        return ['rows' => $out, 'ok' => count($out) - $errors, 'errors' => $errors];
    }

    /**
     * Writes every row, or nothing. Returns how many products were made.
     *
     * @throws BusinessRuleException import_has_errors when a row still fails its check
     */
    public function import(User $user, string $csv): int
    {
        $result = $this->check($user, $csv);
        if ($result['errors'] > 0) {
            throw new BusinessRuleException('import_has_errors', 'Some rows have problems. Fix the file and try again.', ['rows' => $result['rows']]);
        }

        [$rows] = $this->rows($csv);
        $lookups = $this->lookups($user->store_id);

        return DB::transaction(function () use ($user, $rows, $lookups) {
            $count = 0;
            $seenNames = [];
            $seenBarcodes = [];
            foreach ($rows as $row) {
                $problems = [];
                $prepared = $this->prepare($row, $lookups, $problems, $seenNames, $seenBarcodes);
                if ($problems !== [] || $prepared === null) {
                    // Cannot happen after a clean check in the same transaction, but never write a doubtful row.
                    throw new BusinessRuleException('import_has_errors', 'Some rows have problems. Fix the file and try again.');
                }
                $product = $this->saveProduct->handle($user, $prepared['product']);
                if ($prepared['opening'] !== null) {
                    $this->openingStock->handle($user, $product, [$prepared['opening']], 'CSV import');
                }
                $count++;
            }

            return $count;
        });
    }

    /** The CSV the owner fills in: header plus two example rows. */
    public static function template(): string
    {
        $out = fopen('php://memory', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, self::COLUMNS);
        foreach (self::EXAMPLE_ROWS as $row) {
            fputcsv($out, $row);
        }
        rewind($out);

        return stream_get_contents($out);
    }

    /**
     * @return array{0: array<int, array<string, string>>, 1: list<string>} rows keyed by file line, and file-level problems
     */
    private function rows(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        if (! mb_check_encoding($csv, 'UTF-8')) {
            return [[], ['The file is not UTF-8 text. Save it as "CSV UTF-8" and try again.']];
        }
        $handle = fopen('php://memory', 'w+');
        fwrite($handle, $csv);
        rewind($handle);

        $header = fgetcsv($handle, escape: '');
        if ($header === false || $header === [null]) {
            return [[], ['The file is empty.']];
        }
        $header = array_map(fn ($h) => trim((string) $h), $header);
        $known = array_flip(self::COLUMNS);
        $unknown = array_values(array_filter($header, fn ($h) => $h !== '' && ! isset($known[$h])));
        if (! in_array('Name', $header, true)) {
            return [[], ['The first line must hold the column names from the template; "Name" is missing.']];
        }
        if ($unknown !== []) {
            return [[], ['Unknown columns: '.implode(', ', $unknown).'. Use the column names from the template.']];
        }

        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($handle, escape: '')) !== false) {
            $line++;
            if ($cells === [null] || implode('', array_map(fn ($c) => trim((string) $c), $cells)) === '') {
                continue; // blank line
            }
            $row = [];
            foreach ($header as $i => $column) {
                if ($column !== '') {
                    $row[$column] = trim((string) ($cells[$i] ?? ''));
                }
            }
            $rows[$line] = $row;
            if (count($rows) > self::MAX_ROWS) {
                return [[], ['More than '.self::MAX_ROWS.' rows. Split the file.']];
            }
        }
        if ($rows === []) {
            return [[], ['The file has no product rows under the column names.']];
        }

        return [$rows, []];
    }

    /** @return array<string, mixed> */
    private function lookups(int $storeId): array
    {
        return [
            'units' => Unit::all()->keyBy(fn (Unit $u) => mb_strtoupper($u->code)),
            'taxes' => TaxRate::where('is_active', true)->get()->keyBy(fn (TaxRate $t) => mb_strtolower($t->name)),
            'schedules' => DrugSchedule::where('is_enabled', true)->get()->keyBy(fn (DrugSchedule $s) => mb_strtoupper($s->code)),
            'categories' => Category::where('store_id', $storeId)->get()->keyBy(fn (Category $c) => mb_strtolower($c->name)),
            'names' => Product::where('store_id', $storeId)->pluck('name')->map(fn ($n) => SaveProduct::nameKey($n))->flip()->all(),
            'barcodes' => ProductBarcode::where('store_id', $storeId)->pluck('barcode')->flip()->all(),
            'store_id' => $storeId,
        ];
    }

    /**
     * Turns one CSV row into SaveProduct / AddOpeningStock input, collecting problems in words.
     *
     * @param  array<string, string>  $row
     * @param  array<string, mixed>  $lookups
     * @param  list<string>  $problems
     * @param  array<string, int>  $seenNames
     * @param  array<string, int>  $seenBarcodes
     * @return array{product: array<string, mixed>, opening: array<string, mixed>|null}|null
     */
    private function prepare(array $row, array $lookups, array &$problems, array &$seenNames, array &$seenBarcodes): ?array
    {
        $get = fn (string $column) => $row[$column] ?? '';

        $type = mb_strtolower($get('Type'));
        if (! in_array($type, [Product::TYPE_MEDICAL, Product::TYPE_GENERAL], true)) {
            $problems[] = 'Type must be "medical" or "general".';
        }

        // The same limits as the product screen (ProductRequest), so an imported row is one the screen could have saved.
        foreach (['Local name' => 150, 'Brand' => 100, 'Manufacturer' => 150, 'Rack' => 50, 'Generic name' => 200, 'Strength' => 50] as $column => $max) {
            if (mb_strlen($get($column)) > $max) {
                $problems[] = "{$column} is too long (up to {$max} characters).";
            }
        }

        $name = $get('Name');
        if ($name === '' || mb_strlen($name) > 150) {
            $problems[] = 'Name is required (up to 150 characters).';
        } else {
            $key = SaveProduct::nameKey($name);
            if (isset($lookups['names'][$key])) {
                $problems[] = "\"{$name}\" is already in the shop. The import adds products; it does not change them.";
            } elseif (isset($seenNames[$key])) {
                $problems[] = "\"{$name}\" appears twice in the file (first on line {$seenNames[$key]}).";
            }
        }

        $taxName = mb_strtolower($get('GST'));
        $tax = $lookups['taxes'][$taxName] ?? null;
        if ($tax === null) {
            $problems[] = 'GST must be one of: '.$lookups['taxes']->pluck('name')->implode(', ').'.';
        }

        $base = $lookups['units'][mb_strtoupper($get('Base unit'))] ?? null;
        if ($base === null) {
            $problems[] = 'Base unit must be a unit code such as '.$lookups['units']->keys()->take(6)->implode(', ').'.';
        }
        $pack = null;
        $packSize = null;
        if ($get('Pack unit') !== '') {
            $pack = $lookups['units'][mb_strtoupper($get('Pack unit'))] ?? null;
            if ($pack === null) {
                $problems[] = 'Pack unit is not a known unit code.';
            } elseif ($base !== null && $pack->id === $base->id) {
                $problems[] = 'Pack unit must differ from the base unit.';
            }
            if (! preg_match('/^\d+$/', $get('Pack size')) || (int) $get('Pack size') < 2) {
                $problems[] = 'Pack size must be a whole number of 2 or more when a pack unit is given.';
            } else {
                $packSize = (int) $get('Pack size');
            }
        } elseif ($get('Pack size') !== '' && $get('Pack size') !== '1') {
            $problems[] = 'Pack size needs a pack unit.';
        }

        $mrp = $this->paise($get('MRP'), 'MRP', $problems, allowEmpty: true);
        $selling = $this->paise($get('Selling price'), 'Selling price', $problems, allowEmpty: false);
        if ($selling !== null && $selling < 1) {
            $problems[] = 'Selling price must be more than 0.';
        }
        if ($mrp !== null && $selling !== null && $mrp > 0 && $selling > $mrp) {
            $problems[] = 'Selling price cannot be more than MRP.';
        }

        $hsn = $get('HSN');
        if ($hsn !== '' && ! preg_match('/^[0-9]{4,8}$/', $hsn)) {
            $problems[] = 'HSN must be 4 to 8 digits.';
        }

        $minStock = 0;
        if ($get('Minimum stock') !== '') {
            if (! preg_match('/^\d+$/', $get('Minimum stock'))) {
                $problems[] = 'Minimum stock must be a whole number.';
            } else {
                $minStock = (int) $get('Minimum stock');
            }
        }

        $barcodes = [];
        foreach (preg_split('/[\s,;]+/', $get('Barcodes'), -1, PREG_SPLIT_NO_EMPTY) as $code) {
            if (! preg_match('/^[A-Za-z0-9-]{4,40}$/', $code)) {
                $problems[] = "Barcode \"{$code}\" must be 4 to 40 letters, digits or dashes.";
            } elseif (isset($lookups['barcodes'][$code])) {
                $problems[] = "Barcode {$code} already belongs to a product in the shop.";
            } elseif (isset($seenBarcodes[$code])) {
                $problems[] = "Barcode {$code} appears twice in the file (first on line {$seenBarcodes[$code]}).";
            } else {
                $barcodes[] = ['barcode' => $code];
            }
        }

        $schedule = null;
        if ($type === Product::TYPE_MEDICAL && $get('Schedule') !== '') {
            $schedule = $lookups['schedules'][mb_strtoupper($get('Schedule'))] ?? null;
            if ($schedule === null) {
                $problems[] = 'Schedule must be one of: '.$lookups['schedules']->keys()->implode(', ').'.';
            }
        }

        $category = null;
        if ($get('Category') !== '') {
            $category = $lookups['categories'][mb_strtolower($get('Category'))] ?? null;
            if ($category === null) {
                $problems[] = "Category \"{$get('Category')}\" does not exist. Add it first, or leave the column empty.";
            }
        }

        // Opening stock, optional: quantity in the pricing unit at a cost per pricing unit.
        $opening = null;
        $qtyText = $get('Opening qty');
        if ($qtyText !== '' && $qtyText !== '0') {
            if (! preg_match('/^\d+$/', $qtyText)) {
                $problems[] = 'Opening qty must be a whole number of packs (or units when there is no pack).';
            }
            $cost = $this->paise($get('Opening cost'), 'Opening cost', $problems, allowEmpty: false);
            $expiry = null;
            if ($get('Expiry') !== '') {
                $expiry = $this->expiry($get('Expiry'));
                if ($expiry === null) {
                    $problems[] = 'Expiry must be YYYY-MM or YYYY-MM-DD.';
                } elseif ($expiry < ShopClock::todayString()) {
                    $problems[] = 'Expiry is already past; expired stock cannot be added for sale.';
                }
            }
            if ($type === Product::TYPE_MEDICAL) {
                if ($get('Batch no') === '') {
                    $problems[] = 'Batch no is required for a medicine with opening stock.';
                }
                if ($expiry === null && $get('Expiry') === '') {
                    $problems[] = 'Expiry is required for a medicine with opening stock.';
                }
            }
            $opening = [
                'qty' => (int) $qtyText,
                'cost_paise' => $cost ?? 0,
                'batch_no' => $get('Batch no') ?: null,
                'expiry_date' => $expiry,
                'mrp_paise' => $mrp,
                'selling_price_paise' => $selling,
            ];
        } elseif ($get('Batch no') !== '' || $get('Expiry') !== '' || $get('Opening cost') !== '') {
            $problems[] = 'Batch no, Expiry and Opening cost need an Opening qty.';
        }

        if ($problems !== []) {
            return null;
        }
        $seenNames[SaveProduct::nameKey($name)] = count($seenNames) + 2; // informational: first line seen (approximate when rows were skipped)
        foreach ($barcodes as $b) {
            $seenBarcodes[$b['barcode']] = count($seenBarcodes) + 2;
        }

        return [
            'product' => [
                'type' => $type,
                'name' => $name,
                'name_local' => $get('Local name') ?: null,
                'category_id' => $category?->id,
                'brand' => $get('Brand') ?: null,
                'manufacturer' => $get('Manufacturer') ?: null,
                'hsn_code' => $hsn ?: null,
                'tax_rate_id' => $tax->id,
                'base_unit_id' => $base->id,
                'pack_unit_id' => $pack?->id,
                'pack_size' => $packSize,
                'allow_loose_sale' => $pack !== null && $type === Product::TYPE_GENERAL,
                'mrp_paise' => $mrp ?? 0,
                'selling_price_paise' => $selling,
                'min_stock' => $minStock,
                'rack_location' => $get('Rack') ?: null,
                'barcodes' => $barcodes,
                'medicine' => $type === Product::TYPE_MEDICAL ? [
                    'generic_name' => $get('Generic name') ?: null,
                    'strength' => $get('Strength') ?: null,
                    'drug_schedule_id' => $schedule?->id,
                ] : null,
            ],
            'opening' => $opening,
        ];
    }

    /** @param list<string> $problems */
    private function paise(string $text, string $column, array &$problems, bool $allowEmpty): ?int
    {
        if ($text === '') {
            if (! $allowEmpty) {
                $problems[] = "{$column} is required.";
            }

            return null;
        }
        try {
            $paise = Money::parseRupees(str_replace([',', '₹'], '', $text));
        } catch (InvalidArgumentException) {
            $problems[] = "{$column} must be an amount in rupees, such as 30 or 30.50.";

            return null;
        }
        if ($paise < 0 || $paise > 100000000) {
            $problems[] = "{$column} is out of range.";

            return null;
        }

        return $paise;
    }

    /** "2028-05" → last day of that month; "2028-05-31" as is. */
    private function expiry(string $text): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', $text, $m)) {
            $text .= '-01';
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $text);

            return $date && (int) $m[2] >= 1 && (int) $m[2] <= 12 ? $date->endOfMonth()->toDateString() : null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text)) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $text);

            return $date && $date->toDateString() === $text ? $text : null;
        }

        return null;
    }
}
