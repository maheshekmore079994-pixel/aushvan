<?php

namespace App\Domain\Uploads;

use App\Models\Attachment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stores an upload on the private disk (SECURITY_AND_BACKUP "File uploads"): the type is read from the bytes,
 * images are re-encoded as JPEG (which also strips anything hidden in the file) and shrunk to a size a shop PC
 * and a phone can show quickly, with a small thumbnail beside; a PDF is kept as it is. Names are random.
 */
class FileStore
{
    public const DISK = 'local';

    public const MAX_SIDE = 1280;

    public const THUMB_SIDE = 240;

    public const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    public function store(User $user, Model $owner, string $kind, UploadedFile $file): Attachment
    {
        $mime = (string) $file->getMimeType(); // from the content, not the extension
        $isImage = in_array($mime, self::IMAGE_MIMES, true);
        if (! $isImage && $mime !== 'application/pdf') {
            throw ValidationException::withMessages(['file' => 'Only a photo (JPEG, PNG, WebP) or a PDF can be attached.']);
        }
        if ($kind === Attachment::PRODUCT_PHOTO && ! $isImage) {
            throw ValidationException::withMessages(['file' => 'A product photo must be a picture.']);
        }

        $disk = Storage::disk(self::DISK);
        $folder = "uploads/{$user->store_id}/{$kind}";
        $name = Str::lower((string) Str::ulid());

        if ($isImage) {
            $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
            if ($image === false) {
                throw ValidationException::withMessages(['file' => 'This picture could not be read.']);
            }
            $path = "{$folder}/{$name}.jpg";
            $thumbPath = "{$folder}/{$name}_t.jpg";
            [$width, $height] = $this->writeJpeg($image, $disk->path($path), self::MAX_SIDE);
            $this->writeJpeg($image, $disk->path($thumbPath), self::THUMB_SIDE);
            imagedestroy($image);
            $mime = 'image/jpeg';
            $size = (int) $disk->size($path);
        } else {
            $path = "{$folder}/{$name}.pdf";
            $thumbPath = null;
            $width = $height = null;
            $disk->putFileAs($folder, $file, "{$name}.pdf");
            $size = (int) $file->getSize();
        }

        return DB::transaction(function () use ($user, $owner, $kind, $path, $thumbPath, $mime, $size, $width, $height, $file) {
            if ($kind === Attachment::PRODUCT_PHOTO) {
                // One photo per product: the old one goes.
                foreach (Attachment::where('owner_type', $owner->getMorphClass())->where('owner_id', $owner->getKey())->where('kind', $kind)->get() as $old) {
                    $this->delete($old);
                }
            }

            return Attachment::create([
                'store_id' => $user->store_id,
                'kind' => $kind,
                'owner_type' => $owner->getMorphClass(),
                'owner_id' => $owner->getKey(),
                'path' => $path,
                'thumb_path' => $thumbPath,
                'mime' => $mime,
                'size_bytes' => $size,
                'width' => $width,
                'height' => $height,
                'original_name' => Str::limit($file->getClientOriginalName(), 110, ''),
                'user_id' => $user->id,
                'created_at' => now(),
            ])->refresh();
        });
    }

    /** Removes the row and its files. */
    public function delete(Attachment $attachment): void
    {
        $disk = Storage::disk(self::DISK);
        $attachment->delete();
        $disk->delete(array_filter([$attachment->path, $attachment->thumb_path]));
    }

    /**
     * Writes $image as a JPEG no larger than $maxSide on its longer side.
     *
     * @return array{int, int} width and height written
     */
    private function writeJpeg(\GdImage $image, string $target, int $maxSide): array
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, $maxSide / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $white); // transparent PNG areas become white
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        $dir = dirname($target);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        imagejpeg($canvas, $target, 82);
        imagedestroy($canvas);

        return [$newWidth, $newHeight];
    }
}
