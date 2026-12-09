<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Shared\Audit;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\DrugSchedule;
use App\Models\TaxRate;
use App\Models\Unit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The lists behind the product form: categories (per shop), units, GST rates and drug schedules (shared).
 * Settings → Lists, `settings.manage`. Nothing here is ever deleted while a product refers to it.
 */
class MasterDataController extends Controller
{
    public const SCOPES = ['medical', 'general', 'both'];

    public const TAX_KINDS = ['taxable', 'nil', 'exempt', 'non_gst'];

    public const SCHEDULE_FLAGS = [
        'requires_prescription', 'requires_prescriber', 'requires_patient', 'requires_pharmacist', 'requires_register', 'keep_prescription_copy',
    ];

    public function index(Request $request): JsonResponse
    {
        $storeId = $request->user()->store_id;
        $categoryUse = DB::table('products')->where('store_id', $storeId)->whereNotNull('category_id')
            ->groupBy('category_id')->selectRaw('category_id, COUNT(*) AS n')->pluck('n', 'category_id');
        $unitUse = DB::table('product_units')->groupBy('unit_id')->selectRaw('unit_id, COUNT(*) AS n')->pluck('n', 'unit_id');
        $taxUse = DB::table('products')->groupBy('tax_rate_id')->selectRaw('tax_rate_id, COUNT(*) AS n')->pluck('n', 'tax_rate_id');
        $scheduleUse = DB::table('medicine_details')->whereNotNull('drug_schedule_id')
            ->groupBy('drug_schedule_id')->selectRaw('drug_schedule_id, COUNT(*) AS n')->pluck('n', 'drug_schedule_id');

        return response()->json([
            'categories' => Category::where('store_id', $storeId)->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn (Category $c) => $this->category($c, (int) ($categoryUse[$c->id] ?? 0)))->values(),
            'units' => Unit::orderBy('name')->get()->map(fn (Unit $u) => $this->unit($u, (int) ($unitUse[$u->id] ?? 0)))->values(),
            'tax_rates' => TaxRate::orderBy('rate_percent')->orderBy('name')->get()->map(fn (TaxRate $r) => $this->taxRate($r, (int) ($taxUse[$r->id] ?? 0)))->values(),
            'drug_schedules' => DrugSchedule::orderBy('sort_order')->orderBy('code')->get()
                ->map(fn (DrugSchedule $s) => $this->schedule($s, (int) ($scheduleUse[$s->id] ?? 0)))->values(),
        ]);
    }

    // ----- categories (per shop) -----

    public function storeCategory(Request $request): JsonResponse
    {
        $storeId = $request->user()->store_id;
        $data = $this->categoryData($request, $storeId, null);
        $category = Category::create($data + [
            'store_id' => $storeId,
            'sort_order' => (int) Category::where('store_id', $storeId)->max('sort_order') + 1,
        ])->refresh();
        Audit::log('master.category_created', $category);

        return response()->json($this->category($category, 0), 201);
    }

    public function updateCategory(Request $request, Category $category): JsonResponse
    {
        abort_unless($category->store_id === $request->user()->store_id, 404);
        $old = $category->only(['name', 'name_local', 'scope']);
        $category->update($this->categoryData($request, $category->store_id, $category->id));
        Audit::log('master.category_updated', $category, $old, $category->only(['name', 'name_local', 'scope']));

        return response()->json($this->category($category->refresh(), $this->categoryUse($category)));
    }

    /** Hides a category nobody uses. One with products keeps its rows (409 `in_use`). */
    public function destroyCategory(Request $request, Category $category): Response
    {
        abort_unless($category->store_id === $request->user()->store_id, 404);
        if ($this->categoryUse($category) > 0) {
            throw new BusinessRuleException('in_use', 'Products use this entry.', ['count' => $this->categoryUse($category)]);
        }
        $category->delete();
        Audit::log('master.category_deleted', $category);

        return response()->noContent();
    }

    // ----- units (shared) -----

    public function storeUnit(Request $request): JsonResponse
    {
        $unit = Unit::create($this->unitData($request, null))->refresh();
        Audit::log('master.unit_created', $unit);

        return response()->json($this->unit($unit, 0), 201);
    }

    /** The code of a unit in use is frozen: products, bills and labels carry it. */
    public function updateUnit(Request $request, Unit $unit): JsonResponse
    {
        $old = $unit->only(['code', 'name', 'name_local']);
        $data = $this->unitData($request, $unit);
        if ($data['code'] !== $unit->code && $this->unitUse($unit) > 0) {
            throw ValidationException::withMessages(['code' => ['Products use this unit; its code cannot change.']]);
        }
        $unit->update($data);
        Audit::log('master.unit_updated', $unit, $old, $unit->only(['code', 'name', 'name_local']));

        return response()->json($this->unit($unit->refresh(), $this->unitUse($unit)));
    }

    public function destroyUnit(Unit $unit): Response
    {
        if ($this->unitUse($unit) > 0) {
            throw new BusinessRuleException('in_use', 'Products use this entry.', ['count' => $this->unitUse($unit)]);
        }
        $unit->delete();
        Audit::log('master.unit_deleted', $unit);

        return response()->noContent();
    }

    // ----- GST rates (shared) -----

    public function storeTaxRate(Request $request): JsonResponse
    {
        $rate = TaxRate::create($this->taxRateData($request, null))->refresh();
        Audit::log('master.tax_rate_created', $rate);

        return response()->json($this->taxRate($rate, 0), 201);
    }

    /** A changed percentage applies to bills from now on; finished bills keep the rate they were made with. */
    public function updateTaxRate(Request $request, TaxRate $taxRate): JsonResponse
    {
        $old = $taxRate->only(['name', 'rate_percent', 'cess_percent', 'kind', 'is_active']);
        $data = $this->taxRateData($request, $taxRate);
        if (! $data['is_active'] && $taxRate->is_active && TaxRate::where('is_active', true)->where('id', '!=', $taxRate->id)->doesntExist()) {
            throw new BusinessRuleException('last_active_rate', 'At least one GST rate must stay active.');
        }
        $taxRate->update($data);
        Audit::log('master.tax_rate_updated', $taxRate, $old, $taxRate->only(['name', 'rate_percent', 'cess_percent', 'kind', 'is_active']));

        return response()->json($this->taxRate($taxRate->refresh(), $this->taxUse($taxRate)));
    }

    // ----- drug schedules (shared) -----

    public function storeSchedule(Request $request): JsonResponse
    {
        $schedule = DrugSchedule::create($this->scheduleData($request, null) + [
            'sort_order' => (int) DrugSchedule::max('sort_order') + 1,
        ])->refresh();
        Audit::log('master.schedule_created', $schedule);

        return response()->json($this->schedule($schedule, 0), 201);
    }

    /** The code of a schedule in use is frozen: registers and reports are keyed by it. */
    public function updateSchedule(Request $request, DrugSchedule $schedule): JsonResponse
    {
        $fields = array_merge(['code', 'name', 'register_retention_years', 'warning_text', 'is_enabled'], self::SCHEDULE_FLAGS);
        $old = $schedule->only($fields);
        $data = $this->scheduleData($request, $schedule);
        if ($data['code'] !== $schedule->code && $this->scheduleUse($schedule) > 0) {
            throw ValidationException::withMessages(['code' => ['Medicines use this schedule; its code cannot change.']]);
        }
        $schedule->update($data);
        Audit::log('master.schedule_updated', $schedule, $old, $schedule->only($fields));

        return response()->json($this->schedule($schedule->refresh(), $this->scheduleUse($schedule)));
    }

    // ----- validation -----

    /** @return array<string, mixed> */
    private function categoryData(Request $request, int $storeId, ?int $exceptId): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'name_local' => ['nullable', 'string', 'max:100'],
            'scope' => ['required', Rule::in(self::SCOPES)],
        ]);
        $name = trim($data['name']);
        $clash = Category::where('store_id', $storeId)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
        if ($clash) {
            throw ValidationException::withMessages(['name' => ['A category with this name already exists.']]);
        }

        return ['name' => $name, 'name_local' => $this->trimmed($data['name_local'] ?? null), 'scope' => $data['scope']];
    }

    /** @return array<string, mixed> */
    private function unitData(Request $request, ?Unit $except): array
    {
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code', '')))]);
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[A-Z0-9]{1,10}$/', Rule::unique('units', 'code')->ignore($except?->id)],
            'name' => ['required', 'string', 'max:50'],
            'name_local' => ['nullable', 'string', 'max:50'],
        ]);

        return ['code' => $data['code'], 'name' => trim($data['name']), 'name_local' => $this->trimmed($data['name_local'] ?? null)];
    }

    /** @return array<string, mixed> */
    private function taxRateData(Request $request, ?TaxRate $except): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:50', Rule::unique('tax_rates', 'name')->ignore($except?->id)],
            'rate_percent' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'cess_percent' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'kind' => ['required', Rule::in(self::TAX_KINDS)],
            'is_active' => ['nullable', 'boolean'],
        ]);
        if ($data['kind'] !== 'taxable' && ((float) $data['rate_percent'] > 0 || (float) ($data['cess_percent'] ?? 0) > 0)) {
            throw ValidationException::withMessages(['rate_percent' => ['Only a taxable rate can be above 0%.']]);
        }

        return [
            'name' => trim($data['name']),
            'rate_percent' => number_format((float) $data['rate_percent'], 2, '.', ''),
            'cess_percent' => number_format((float) ($data['cess_percent'] ?? 0), 2, '.', ''),
            'kind' => $data['kind'],
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];
    }

    /** @return array<string, mixed> */
    private function scheduleData(Request $request, ?DrugSchedule $except): array
    {
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code', '')))]);
        $rules = [
            'code' => ['required', 'string', 'regex:/^[A-Z0-9]{1,10}$/', Rule::unique('drug_schedules', 'code')->ignore($except?->id)],
            'name' => ['required', 'string', 'max:100'],
            'register_retention_years' => ['nullable', 'integer', 'min:1', 'max:20'],
            'warning_text' => ['nullable', 'string', 'max:300'],
            'is_enabled' => ['nullable', 'boolean'],
        ];
        foreach (self::SCHEDULE_FLAGS as $flag) {
            $rules[$flag] = ['nullable', 'boolean'];
        }
        $data = $request->validate($rules);
        $out = [
            'code' => $data['code'],
            'name' => trim($data['name']),
            'register_retention_years' => (int) ($data['register_retention_years'] ?? $except?->register_retention_years ?? 2),
            'warning_text' => $this->trimmed($data['warning_text'] ?? null),
            'is_enabled' => (bool) ($data['is_enabled'] ?? $except?->is_enabled ?? true),
        ];
        foreach (self::SCHEDULE_FLAGS as $flag) {
            $out[$flag] = (bool) ($data[$flag] ?? $except?->{$flag} ?? false);
        }
        // A prescription-only schedule always needs the prescriber and the patient on record.
        if ($out['requires_prescription']) {
            $out['requires_prescriber'] = true;
            $out['requires_patient'] = true;
        }

        return $out;
    }

    private function trimmed(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    // ----- counts and shapes -----

    private function categoryUse(Category $c): int
    {
        return DB::table('products')->where('category_id', $c->id)->count();
    }

    private function unitUse(Unit $u): int
    {
        return DB::table('product_units')->where('unit_id', $u->id)->count();
    }

    private function taxUse(TaxRate $r): int
    {
        return DB::table('products')->where('tax_rate_id', $r->id)->count();
    }

    private function scheduleUse(DrugSchedule $s): int
    {
        return DB::table('medicine_details')->where('drug_schedule_id', $s->id)->count();
    }

    /** @return array<string, mixed> */
    private function category(Category $c, int $inUse): array
    {
        return ['id' => $c->id, 'name' => $c->name, 'name_local' => $c->name_local, 'scope' => $c->scope, 'in_use' => $inUse];
    }

    /** @return array<string, mixed> */
    private function unit(Unit $u, int $inUse): array
    {
        return ['id' => $u->id, 'code' => $u->code, 'name' => $u->name, 'name_local' => $u->name_local, 'in_use' => $inUse];
    }

    /** @return array<string, mixed> */
    private function taxRate(TaxRate $r, int $inUse): array
    {
        return [
            'id' => $r->id, 'name' => $r->name, 'rate_percent' => $r->rate_percent, 'cess_percent' => $r->cess_percent,
            'kind' => $r->kind, 'is_active' => $r->is_active, 'in_use' => $inUse,
        ];
    }

    /** @return array<string, mixed> */
    private function schedule(DrugSchedule $s, int $inUse): array
    {
        return $s->only(array_merge(['id', 'code', 'name', 'register_retention_years', 'warning_text', 'is_enabled'], self::SCHEDULE_FLAGS)) + ['in_use' => $inUse];
    }
}
