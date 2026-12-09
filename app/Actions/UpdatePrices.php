<?php

namespace App\Actions;

use App\Domain\Shared\Audit;
use App\Enums\Permission;
use App\Exceptions\BusinessRuleException;
use App\Models\Product;
use App\Models\StockBatch;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Bulk price update: new MRP / selling price for many products in one transaction (all or nothing).
 * Optionally the batches in stock take the new prices too, since the sale screen charges the batch price (V2).
 * Every change is a row in product_price_history with source "bulk_price".
 */
class UpdatePrices
{
    public const SOURCE = 'bulk_price';

    /**
     * @param  list<array{id: int, version: int, mrp_paise: int, selling_price_paise: int}>  $items
     * @return array{updated: int, unchanged: int, batches_updated: int}
     */
    public function handle(User $user, array $items, bool $applyToStock, ?string $note = null): array
    {
        return DB::transaction(function () use ($user, $items, $applyToStock, $note) {
            $ids = array_column($items, 'id');
            $products = Product::where('store_id', $user->store_id)->whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
            if ($products->count() !== count(array_unique($ids))) {
                throw new BusinessRuleException('product_not_found', 'One of the products no longer exists.');
            }

            $updated = $unchanged = $batchesUpdated = 0;
            $changes = [];
            foreach ($items as $line => $item) {
                /** @var Product $product */
                $product = $products[$item['id']];
                $isMedicine = $product->type === Product::TYPE_MEDICAL;
                if (! $user->can(Permission::PRODUCTS_MANAGE) && ! ($isMedicine && $user->can(Permission::MEDICINES_MANAGE))) {
                    throw new AuthorizationException('You may not change the prices of '.($isMedicine ? 'medicines.' : 'general items.'));
                }
                if ((int) $item['version'] !== $product->version) {
                    throw new BusinessRuleException('stale_version', 'This product was changed by someone else. Reload and try again.', ['line' => $line, 'product_id' => $product->id]);
                }
                $mrp = (int) $item['mrp_paise'];
                $selling = (int) $item['selling_price_paise'];
                if ($mrp > 0 && $selling > $mrp) {
                    throw new BusinessRuleException('price_above_mrp', 'Selling price cannot be more than MRP.', ['line' => $line, 'product_id' => $product->id]);
                }
                if ($mrp === $product->mrp_paise && $selling === $product->selling_price_paise) {
                    $unchanged++;

                    continue;
                }

                $before = $product->only(['mrp_paise', 'selling_price_paise']);
                $product->update(['mrp_paise' => $mrp, 'selling_price_paise' => $selling, 'version' => $product->version + 1]);
                foreach (['mrp' => 'mrp_paise', 'selling_price' => 'selling_price_paise'] as $field => $column) {
                    if ($before[$column] !== $product->{$column}) {
                        $this->history($product->id, null, $field, $before[$column], $product->{$column}, $user->id);
                    }
                }
                $changes[] = ['id' => $product->id, 'name' => $product->name] + $before + ['new_mrp_paise' => $mrp, 'new_selling_price_paise' => $selling];
                $updated++;

                if ($applyToStock) {
                    $batches = StockBatch::where('product_id', $product->id)->where(fn ($q) => $q->where('qty_sellable', '>', 0)->orWhere('qty_unsellable', '>', 0))->get();
                    foreach ($batches as $batch) {
                        $old = $batch->only(['mrp_paise', 'selling_price_paise']);
                        // A batch keeps a printed MRP of its own; it is only replaced when the operator typed one.
                        $batchMrp = $mrp > 0 ? $mrp : $batch->mrp_paise;
                        if ($batchMrp > 0 && $selling > $batchMrp) {
                            throw new BusinessRuleException('price_above_mrp', 'Selling price cannot be more than the MRP printed on batch '.$batch->batch_no.'.', ['line' => $line, 'product_id' => $product->id, 'batch_id' => $batch->id]);
                        }
                        if ($old['mrp_paise'] === $batchMrp && $old['selling_price_paise'] === $selling) {
                            continue;
                        }
                        $batch->update(['mrp_paise' => $batchMrp, 'selling_price_paise' => $selling]);
                        foreach (['mrp' => 'mrp_paise', 'selling_price' => 'selling_price_paise'] as $field => $column) {
                            if ($old[$column] !== $batch->{$column}) {
                                $this->history($product->id, $batch->id, $field, $old[$column], $batch->{$column}, $user->id);
                            }
                        }
                        $batchesUpdated++;
                    }
                }
            }

            if ($updated > 0) {
                Audit::log('products.prices_updated', null, null, ['products' => $changes, 'apply_to_stock' => $applyToStock, 'batches_updated' => $batchesUpdated], $note, $user->id, $user->store_id);
            }

            return ['updated' => $updated, 'unchanged' => $unchanged, 'batches_updated' => $batchesUpdated];
        });
    }

    private function history(int $productId, ?int $batchId, string $field, ?int $old, int $new, int $userId): void
    {
        DB::table('product_price_history')->insert([
            'product_id' => $productId,
            'batch_id' => $batchId,
            'field' => $field,
            'old_paise' => $old,
            'new_paise' => $new,
            'source' => self::SOURCE,
            'user_id' => $userId,
            'created_at' => now(),
        ]);
    }
}
