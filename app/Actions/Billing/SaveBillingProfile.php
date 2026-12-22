<?php

namespace App\Actions\Billing;

use App\Models\BillingProfile;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ActivityLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Save the business identity and defaults. A new logo is stored under its
 * content hash and never overwritten, so documents frozen with an older
 * logo keep printing it.
 */
class SaveBillingProfile
{
    public const LOGO_MAX_BYTES = 512 * 1024;

    public function handle(User $actor, Workspace $workspace, array $data, ?UploadedFile $logo = null, bool $removeLogo = false): BillingProfile
    {
        $profile = $workspace->billingProfile()->firstOrNew();
        $profile->fill($data);
        $profile->workspace_id = $workspace->getKey();

        if ($logo) {
            $profile->logo_path = $this->storeLogo($workspace, $logo);
        } elseif ($removeLogo) {
            $profile->logo_path = null;
        }

        $fields = array_keys($profile->getDirty());
        $profile->save();
        ActivityLogger::record($workspace, $actor, 'billing.settings.updated', $profile, ['fields' => $fields]);

        return $profile;
    }

    private function storeLogo(Workspace $workspace, UploadedFile $file): string
    {
        $path = $file->getRealPath();
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: '';
        $extension = ['image/png' => 'png', 'image/jpeg' => 'jpg'][$mime] ?? null;
        $size = @getimagesize($path);

        if ($extension === null || $size === false || $file->getSize() > self::LOGO_MAX_BYTES) {
            throw ValidationException::withMessages(['logo' => 'The logo must be a PNG or JPEG image of at most 512 KB.']);
        }
        if ($size[0] > 2000 || $size[1] > 2000) {
            throw ValidationException::withMessages(['logo' => 'The logo can be at most 2000 × 2000 pixels.']);
        }

        $target = 'workspaces/'.$workspace->getKey().'/logos/'.hash_file('sha256', $path).'.'.$extension;
        if (! Storage::disk('local')->exists($target) && Storage::disk('local')->putFileAs(dirname($target), $file, basename($target)) === false) {
            throw ValidationException::withMessages(['logo' => 'The logo could not be saved. Try again.']);
        }

        return $target;
    }
}
