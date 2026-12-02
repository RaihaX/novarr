<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One comic file the owner uploads from the web (App\Comics\ComicUploads):
 * uploading (chunks arriving in {inbox}/.uploads/{id}.part), then waiting
 * (an entry of the comics inbox, entry_name, for the comics scan), then
 * imported (result: what it became) or failed (error: why not). Bound to the
 * series it was uploaded for (novel_id: "Upload issues" on its page) the way
 * a grab of "Find more issues" is; unbound, the importer makes or joins the
 * series by name as for any dropped-in file.
 */
class ComicUpload extends Model
{
    public const STATUS_UPLOADING = 'uploading';

    public const STATUS_WAITING = 'waiting';

    public const STATUS_IMPORTED = 'imported';

    public const STATUS_FAILED = 'failed';

    /** The folder (in the inbox, hidden from the scan) where chunks arrive. */
    public const PARTS_DIR = '.uploads';

    protected $fillable = ['user_id', 'novel_id', 'status', 'file_name', 'entry_name', 'size', 'chunk_size', 'received_bytes', 'result', 'error', 'imported_novel_id'];

    protected $casts = [
        'size' => 'integer',
        'chunk_size' => 'integer',
        'received_bytes' => 'integer',
    ];

    public function novel(): BelongsTo
    {
        return $this->belongsTo(Novel::class);
    }

    public function chunks(): int
    {
        return max(1, (int) ceil($this->size / max(1, $this->chunk_size)));
    }

    public function partPath(): string
    {
        return \App\Comics\ComicLibrary::inbox() . '/' . self::PARTS_DIR . '/' . (int) $this->id . '.part';
    }

    public function markerDir(): string
    {
        return \App\Comics\ComicLibrary::inbox() . '/' . self::PARTS_DIR . '/' . (int) $this->id . '.chunks';
    }

    /** "Waiting for the comics scan", "Imported: #1 of Dune", "Not imported: …". */
    public function statusLine(): string
    {
        return match ($this->status) {
            self::STATUS_UPLOADING => 'Uploading (not finished)',
            self::STATUS_WAITING => 'Uploaded: waiting for the comics scan',
            self::STATUS_IMPORTED => 'Imported: ' . ($this->result ?: 'in the comics'),
            self::STATUS_FAILED => 'Not imported: ' . ($this->error ?: 'no reason given'),
            default => (string) $this->status,
        };
    }

    /** The JSON the upload page reads. */
    public function toPayload(): array
    {
        return [
            'id' => (int) $this->id,
            'file_name' => $this->file_name,
            'novel_id' => $this->novel_id ? (int) $this->novel_id : null,
            'status' => $this->status,
            'status_line' => $this->statusLine(),
            'size' => (int) $this->size,
            'chunk_size' => (int) $this->chunk_size,
            'chunks' => $this->chunks(),
            'received_bytes' => (int) $this->received_bytes,
            'imported_novel_id' => $this->imported_novel_id ? (int) $this->imported_novel_id : null,
        ];
    }
}
