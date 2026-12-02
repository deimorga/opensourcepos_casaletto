<?php

namespace App\Libraries;

use CodeIgniter\HTTP\Files\UploadedFile;

/**
 * Server side of the sales agent's voice: validates the recording that comes up from the browser and
 * recognises the spoken approve/cancel commands.
 *
 * See docs/Tecnico/agente-de-ventas-contratos.md section 4 (lane G) and agente-de-ventas.md 6 and 12.
 */
class Sales_agent_voice
{
    public const MAX_BYTES = 1048576;

    /**
     * Real types (from the content, via finfo) we accept. What a browser's MediaRecorder produces:
     * Chrome/Firefox webm or ogg with opus, Safari mp4/m4a. libmagic reports a webm/mp4 recording
     * as `video/*` even when it holds only audio (verified: a webm/opus file is `video/webm`, an
     * mp4/aac file `video/mp4`, an m4a `audio/x-m4a`, ogg `audio/ogg`, wav `audio/x-wav`), and old
     * libmagic builds call webm `video/x-matroska`, so those are listed too.
     */
    private const ALLOWED_MIMES = [
        'audio/webm', 'video/webm',
        'audio/ogg', 'application/ogg', 'video/ogg',
        'audio/mp4', 'audio/x-m4a', 'audio/m4a', 'video/mp4',
        'audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave',
        'audio/x-matroska', 'video/x-matroska',
    ];

    private const COMMANDS = [
        'aprobar'    => 'approve',
        'aprobado'   => 'approve',
        'confirmar'  => 'approve',
        'confirmado' => 'approve',
        'cancelar'   => 'cancel',
    ];

    private ?string $last_error = null;

    /**
     * Validates the upload: present, no upload error, a genuine PHP upload, 1..MAX_BYTES bytes and a
     * real MIME type (read from the content, never the client's declared type) in the allow-list.
     * The client's file name is never used.
     *
     * Returns the temp path and the real type, or null; then last_error() says why.
     *
     * The temp file is NOT moved: PHP deletes an upload's temp file by itself when the request ends,
     * so the audio is never kept. If the caller wants it gone earlier (right after transcribing,
     * before the slow model call) it may `@unlink()` the returned path.
     *
     * @return array{path:string, mime:string}|null
     */
    public function accept_upload(?UploadedFile $file): ?array
    {
        $this->last_error = null;

        if ($file === null) {
            return $this->reject('bad_audio');
        }

        $error = $file->getError();
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return $this->reject('too_long');
        }
        if ($error !== UPLOAD_ERR_OK || ! $this->is_genuine_upload($file)) {
            return $this->reject('bad_audio');
        }

        $path = $file->getTempName();
        $size = $this->size_of($path);

        if ($size > self::MAX_BYTES) {
            return $this->reject('too_long');
        }
        if ($size <= 0) {
            return $this->reject('bad_audio');
        }

        $mime = $file->getMimeType();
        if (! in_array(strtolower($mime), self::ALLOWED_MIMES, true)) {
            return $this->reject('bad_audio');
        }

        return ['path' => $path, 'mime' => strtolower($mime)];
    }

    /**
     * Why the last accept_upload() answered null: 'too_long' (over the size limit) or 'bad_audio'
     * (anything else). Null when the last call was accepted or none was made.
     *
     * @return 'bad_audio'|'too_long'|null
     */
    public function last_error(): ?string
    {
        return $this->last_error;
    }

    /**
     * 'approve' | 'cancel' | null. Only the WHOLE transcript counts, normalised (lowercase, no
     * accents, no punctuation): «¡Aprobar!» is a command, «aprobar y agrega un agua» is not.
     */
    public function command(string $transcript): ?string
    {
        $text = mb_strtolower($transcript, 'UTF-8');
        $text = strtr($text, [
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a',
            'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
        ]);
        // Whatever is not a letter, digit or space (punctuation, ¡ ¿ …) becomes a space, so the
        // words of «aprobar, y …» stay separate and still fail the whole-phrase comparison.
        $text = trim((string) preg_replace('/[^a-z0-9ñ]+/u', ' ', $text));

        return self::COMMANDS[$text] ?? null;
    }

    /**
     * Seam for tests: `is_uploaded_file()` is false for any file a test creates, so the check lives
     * here and a test double overrides it.
     */
    protected function is_genuine_upload(UploadedFile $file): bool
    {
        return $file->isValid();
    }

    /**
     * Seam for tests and for the size on disk (not the client's declared size).
     */
    protected function size_of(string $path): int
    {
        clearstatcache(true, $path);
        $size = @filesize($path);

        return $size === false ? 0 : $size;
    }

    private function reject(string $reason): ?array
    {
        $this->last_error = $reason;

        return null;
    }
}
