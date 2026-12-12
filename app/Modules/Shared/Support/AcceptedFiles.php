<?php

namespace App\Modules\Shared\Support;

use App\Modules\CRM\Exceptions\FieldRuleException;
use Illuminate\Http\UploadedFile;

/**
 * The kinds of file people may keep on a record (tasks, documents): documents and pictures, judged by the file's real content as well as its name, and a file name made safe to print and
 * to put in a header. The one place this is decided.
 */
final class AcceptedFiles
{
    /** Extension => the MIME types that file really is. */
    public const TYPES = [
        'pdf' => ['application/pdf'],
        'png' => ['image/png'], 'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'gif' => ['image/gif'], 'webp' => ['image/webp'],
        'txt' => ['text/plain'], 'csv' => ['text/csv', 'text/plain', 'application/csv'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        'xls' => ['application/vnd.ms-excel', 'application/octet-stream', 'application/x-ole-storage'],
        'doc' => ['application/msword', 'application/octet-stream', 'application/x-ole-storage'],
    ];

    /** Call recordings (Calls): extension => what the file really is. AMR and 3GP are what many Android phones record; a browser may not play them, so they are offered as a download. */
    public const AUDIO = [
        'mp3' => ['audio/mpeg', 'audio/mp3'],
        'm4a' => ['audio/mp4', 'audio/x-m4a', 'video/mp4', 'audio/aac'],
        'aac' => ['audio/aac', 'audio/x-aac', 'audio/x-hx-aac-adts'],
        'wav' => ['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave'],
        'ogg' => ['audio/ogg', 'application/ogg', 'audio/opus'],
        'opus' => ['audio/ogg', 'application/ogg', 'audio/opus'],
        'amr' => ['audio/amr', 'audio/AMR', 'application/octet-stream'],
        '3gp' => ['audio/3gpp', 'video/3gpp'],
    ];

    /** The kinds a browser can play in an <audio> element. */
    public const PLAYABLE_AUDIO = ['mp3', 'm4a', 'aac', 'wav', 'ogg', 'opus'];

    /**
     * The file's extension and real MIME type, once it is a kind that is accepted, no larger than `$maxKb` and its content matches its name.
     *
     * @return array{extension: string, mime: string}
     *
     * @throws FieldRuleException
     */
    public static function check(UploadedFile $file, int $maxKb): array
    {
        return self::checkAgainst($file, $maxKb, self::TYPES, 'That kind of file is not accepted. Use a PDF, a picture, a text or CSV file, or a Word, Excel or PowerPoint document.');
    }

    /**
     * As check(), for a call recording.
     *
     * @return array{extension: string, mime: string}
     *
     * @throws FieldRuleException
     */
    public static function checkAudio(UploadedFile $file, int $maxKb): array
    {
        return self::checkAgainst($file, $maxKb, self::AUDIO, 'That is not a recording this system keeps. Use an MP3, M4A, AAC, WAV, OGG, OPUS, AMR or 3GP file.');
    }

    /** The accept="" list for a recording's file input. */
    public static function acceptAudio(): string
    {
        return implode(',', array_map(fn (string $e) => '.'.$e, array_keys(self::AUDIO)));
    }

    /**
     * @param  array<string, list<string>>  $types
     * @return array{extension: string, mime: string}
     *
     * @throws FieldRuleException
     */
    private static function checkAgainst(UploadedFile $file, int $maxKb, array $types, string $refusal): array
    {
        $extension = strtolower($file->getClientOriginalExtension());

        if (! array_key_exists($extension, $types)) {
            throw new FieldRuleException($refusal);
        }

        if (($file->getSize() ?: 0) > $maxKb * 1024) {
            throw new FieldRuleException('The file is larger than '.self::megabytes($maxKb).' MB.');
        }

        $mime = (string) $file->getMimeType();

        if (! in_array($mime, $types[$extension], true)) {
            throw new FieldRuleException('The file’s content does not match its name (it looks like “'.$mime.'”), so it was not kept.');
        }

        return ['extension' => $extension, 'mime' => $mime];
    }

    /** What a person typed as a file name, made safe to print and to put in a header: no path, no control characters, a sensible length. */
    public static function cleanName(string $name, string $extension): string
    {
        $base = pathinfo($name, PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[^\p{L}\p{N} ._()\-]+/u', '_', basename($base)));
        $base = mb_substr($base === '' ? 'file' : $base, 0, 120);

        return "{$base}.{$extension}";
    }

    /** The accept="" list for a file input. */
    public static function accept(): string
    {
        return implode(',', array_map(fn (string $e) => '.'.$e, array_keys(self::TYPES)));
    }

    private static function megabytes(int $kb): string
    {
        return rtrim(rtrim(number_format($kb / 1024, 1, '.', ''), '0'), '.');
    }
}
