<?php

namespace App\Modules\Calls\Http\Controllers;

use App\Models\User;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\Calls\Services\CallAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * The only way a call recording leaves the private disk: to someone CallAccess lets listen (their own calls; others' with `phone_call.listen`), played in
 * the page or downloaded, never cached. A call of another company or out of reach is "not found".
 */
class CallRecordingController
{
    public function __invoke(Request $request, string $call, CallAccess $access): BinaryFileResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $model = $access->restrict(PhoneCall::query(), $user)->whereKey((int) $call)->firstOrFail();
        abort_unless($access->mayListen($user, $model), $model->hasRecording() ? 403 : 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists((string) $model->recording_path), 404);

        $disposition = HeaderUtils::makeDisposition(
            $request->boolean('download') ? HeaderUtils::DISPOSITION_ATTACHMENT : HeaderUtils::DISPOSITION_INLINE,
            (string) $model->recording_name,
            'recording.'.pathinfo((string) $model->recording_name, PATHINFO_EXTENSION),
        );

        // public = false: a file response is public by default, and somebody's voice must never sit in a shared cache
        return new BinaryFileResponse($disk->path((string) $model->recording_path), 200, [
            'Content-Type' => (string) $model->recording_mime,
            'Content-Disposition' => $disposition,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], false);
    }
}
