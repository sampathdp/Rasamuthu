<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Models\Attachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Stores uploaded files on the private "local" disk. Files are only served through an
 * authorised endpoint, never by a public URL.
 */
class AttachmentService
{
    public const DISK = 'local';

    /** @var list<string> */
    public const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];

    public function store(Model $owner, UploadedFile $file, string $category): Attachment
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: '');
        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            throw new BusinessRuleException('ATTACHMENT_TYPE_NOT_ALLOWED', 'Upload a JPG, PNG, WEBP or PDF file.', status: 422);
        }

        $path = Storage::disk(self::DISK)->putFileAs(
            'attachments/'.class_basename($owner).'/'.$owner->getKey(),
            $file,
            (string) Str::ulid().'.'.$extension,
        );
        if ($path === false) {
            throw new BusinessRuleException('ATTACHMENT_NOT_SAVED', 'The file could not be saved.', status: 500);
        }

        return Attachment::query()->create([
            'attachable_type' => $owner->getMorphClass(),
            'attachable_id' => $owner->getKey(),
            'category' => $category,
            'disk' => self::DISK,
            'path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'mime_type' => (string) ($file->getMimeType() ?: 'application/octet-stream'),
            'size_bytes' => (int) $file->getSize(),
            'sha256' => hash_file('sha256', $file->getRealPath()),
            'uploaded_by' => Auth::id(),
        ]);
    }
}
