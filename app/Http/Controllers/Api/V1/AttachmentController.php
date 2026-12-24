<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Shared\Audit;
use App\Domain\Uploads\FileStore;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Prescription;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Uploads: product photo, supplier invoice photo/scan, prescription photo. Who may attach or remove follows the
 * owner: a product photo needs the product's own manage permission, an invoice needs purchases.manage, a
 * prescription photo needs sales.create to add and medicines.manage to remove. Files are served through a signed link (`files.show`).
 */
class AttachmentController extends Controller
{
    /** 5 MB, as SECURITY_AND_BACKUP.md says. */
    public const MAX_KB = 5120;

    public function store(Request $request, FileStore $files): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(Attachment::KINDS)],
            'owner_id' => ['required', 'integer'],
            'file' => ['required', 'file', 'max:'.self::MAX_KB, 'mimes:jpg,jpeg,png,webp,gif,pdf'],
        ]);
        $owner = $this->owner($request->user(), $data['kind'], (int) $data['owner_id']);

        $attachment = $files->store($request->user(), $owner, $data['kind'], $data['file']);
        Audit::log('attachment.added', $owner, null, ['kind' => $data['kind'], 'attachment_id' => $attachment->id, 'size_bytes' => $attachment->size_bytes]);

        return response()->json($attachment->present(), 201);
    }

    public function destroy(Request $request, Attachment $attachment, FileStore $files): Response
    {
        abort_unless($attachment->store_id === $request->user()->store_id, 404);
        $owner = $this->owner($request->user(), $attachment->kind, $attachment->owner_id, removing: true);

        $files->delete($attachment);
        Audit::log('attachment.removed', $owner, ['kind' => $attachment->kind, 'attachment_id' => $attachment->id], null);

        return response()->noContent();
    }

    /** The file itself, through the signed link (`signed` middleware checks the signature and expiry). */
    public function show(Request $request, Attachment $attachment): BinaryFileResponse
    {
        $path = $request->boolean('thumb') && $attachment->thumb_path ? $attachment->thumb_path : $attachment->path;
        $disk = Storage::disk(FileStore::DISK);
        abort_unless($disk->exists($path), 404);

        return response()->file($disk->path($path), [
            'Content-Type' => $attachment->mime,
            'Cache-Control' => 'private, max-age=86400',
            'Content-Disposition' => 'inline; filename="'.basename($path).'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Finds the owner in the user's shop and checks the permission that goes with the kind (403 / 404). */
    private function owner(User $user, string $kind, int $ownerId, bool $removing = false): Model
    {
        switch ($kind) {
            case Attachment::PRODUCT_PHOTO:
                $product = Product::where('store_id', $user->store_id)->findOrFail($ownerId);
                $allowed = $user->can(Permission::PRODUCTS_MANAGE) || ($product->type === Product::TYPE_MEDICAL && $user->can(Permission::MEDICINES_MANAGE));

                return $allowed ? $product : abort(403);
            case Attachment::PURCHASE_INVOICE:
                $purchase = Purchase::where('store_id', $user->store_id)->findOrFail($ownerId);

                return $user->can(Permission::PURCHASES_MANAGE) ? $purchase : abort(403);
            default:
                // A prescription photo is a Schedule H / H1 record: whoever bills may add one; only whoever keeps the
                // medicine records (the pharmacist or the owner) may remove one. Viewing rights never allow writes.
                $prescription = Prescription::where('store_id', $user->store_id)->findOrFail($ownerId);
                $allowed = $removing ? $user->can(Permission::MEDICINES_MANAGE) : $user->can(Permission::SALES_CREATE);

                return $allowed ? $prescription : abort(403);
        }
    }
}
