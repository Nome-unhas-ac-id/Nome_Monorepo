<?php

namespace App\Http\Controllers;

use App\Enums\AttendeeSource;
use App\Enums\MemoStatus;
use App\Http\Controllers\Concerns\ApiHelpers;
use App\Http\Requests\StoreMemoRequest;
use App\Http\Requests\UpdateMemoRequest;
use App\Models\Memo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class MemoController extends Controller
{
    use ApiHelpers;

    /**
     * Daftar memo: pencarian, filter tanggal/status, dan pagination.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $filters = $request->validate([
                'search'    => ['nullable', 'string', 'max:100'],
                'date_from' => ['nullable', 'date'],
                'date_to'   => ['nullable', 'date', 'after_or_equal:date_from'],
                'status'    => ['nullable', Rule::enum(MemoStatus::class)],
                'per_page'  => ['nullable', 'integer', 'min:1', 'max:50'],
            ]);

            $paginator = $this->accessibleMemos($request)
                ->with('letter:id,memo_id,letter_number')
                ->withCount('attendees')
                ->search($filters['search'] ?? null)
                ->meetingBetween($filters['date_from'] ?? null, $filters['date_to'] ?? null)
                ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
                ->latest('meeting_date')
                ->latest('created_at')
                ->paginate($filters['per_page'] ?? 15);

            // Kolom besar disembunyikan; diganti nomor surat, jumlah peserta, dan cuplikan ringkasan
            $items = $paginator->getCollection()
                ->map(function (Memo $memo): Memo {
                    $memo->setAttribute('letter_number', $memo->letter?->letter_number);
                    $memo->setAttribute('summary_excerpt', $this->excerpt($memo->summary_text));

                    return $memo->makeHidden(['summary_text', 'ai_raw_json', 'letter']);
                })
                ->values();

            return $this->success([
                'items' => $items,
                'meta'  => [
                    'current_page' => $paginator->currentPage(),
                    'per_page'     => $paginator->perPage(),
                    'total'        => $paginator->total(),
                    'last_page'    => $paginator->lastPage(),
                ],
            ], 'Daftar memo berhasil diambil.');
        } catch (ValidationException $e) {
            return $this->error('Validasi gagal.', 422, $e->errors());
        } catch (Throwable $e) {
            Log::error('MemoController@index gagal', ['error' => $e->getMessage()]);

            return $this->error('Gagal mengambil daftar memo.', 500);
        }
    }

    /**
     * Buat memo baru beserta surat dan daftar hadir.
     */
    public function store(StoreMemoRequest $request): JsonResponse
    {
        try {
            $data = $request->validated();

            if ($this->endNotAfterStart($data['meeting_time'] ?? null, $data['meeting_end_time'] ?? null)) {
                return $this->error('Validasi gagal.', 422, ['meeting_end_time' => ['Jam selesai harus setelah jam mulai.']]);
            }

            $memo = DB::transaction(function () use ($data, $request): Memo {
                $memo = Memo::create([
                    ...Arr::except($data, ['letter', 'attendees']),
                    'user_id' => $request->user()->id,
                    'status'  => MemoStatus::Draft,
                ]);

                if (! empty($data['letter'])) {
                    $memo->letter()->create($data['letter']);
                }

                $this->syncAttendees($memo, $data['attendees'] ?? []);

                return $memo;
            });

            return $this->success($memo->load(['letter', 'attendees']), 'Memo berhasil dibuat.', 201);
        } catch (Throwable $e) {
            Log::error('MemoController@store gagal', ['error' => $e->getMessage()]);

            return $this->error('Gagal membuat memo.', 500);
        }
    }

    /**
     * Detail memo.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        try {
            $memo = $this->findMemo($request, $id);

            if ($memo === null) {
                return $this->error('Memo tidak ditemukan.', 404);
            }

            return $this->success(
                $memo->load(['letter', 'attendees', 'latestAudioJob']),
                'Detail memo berhasil diambil.'
            );
        } catch (Throwable $e) {
            Log::error('MemoController@show gagal', ['error' => $e->getMessage()]);

            return $this->error('Gagal mengambil detail memo.', 500);
        }
    }

    /**
     * Ubah memo. Hanya field yang dikirim yang diubah.
     * Jika "attendees" dikirim, daftar lama diganti seluruhnya.
     */
    public function update(UpdateMemoRequest $request, string $id): JsonResponse
    {
        try {
            $memo = $this->findMemo($request, $id);

            if ($memo === null) {
                return $this->error('Memo tidak ditemukan.', 404);
            }

            $data = $request->validated();

            $start = array_key_exists('meeting_time', $data) ? $data['meeting_time'] : $memo->meeting_time;
            $end   = array_key_exists('meeting_end_time', $data) ? $data['meeting_end_time'] : $memo->meeting_end_time;

            if ($this->endNotAfterStart($start, $end)) {
                return $this->error('Validasi gagal.', 422, ['meeting_end_time' => ['Jam selesai harus setelah jam mulai.']]);
            }

            DB::transaction(function () use ($memo, $data): void {
                $memo->update(Arr::except($data, ['letter', 'attendees']));

                if (array_key_exists('letter', $data)) {
                    if ($data['letter'] === null) {
                        $memo->letter()->delete();
                    } else {
                        $memo->letter()->updateOrCreate([], $data['letter']);
                    }
                }

                if (array_key_exists('attendees', $data)) {
                    $this->syncAttendees($memo, $data['attendees'] ?? []);
                }
            });

            return $this->success(
                $memo->refresh()->load(['letter', 'attendees']),
                'Memo berhasil diperbarui.'
            );
        } catch (Throwable $e) {
            Log::error('MemoController@update gagal', ['error' => $e->getMessage()]);

            return $this->error('Gagal memperbarui memo.', 500);
        }
    }

    /**
     * Hapus memo beserta berkas audio yang tersisa.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        try {
            $memo = $this->findMemo($request, $id);

            if ($memo === null) {
                return $this->error('Memo tidak ditemukan.', 404);
            }

            foreach ($memo->audioJobs as $audioJob) {
                if (! empty($audioJob->audio_path)) {
                    Storage::disk('local')->delete($audioJob->audio_path);
                }
            }

            $memo->delete();

            return $this->success(null, 'Memo berhasil dihapus.');
        } catch (Throwable $e) {
            Log::error('MemoController@destroy gagal', ['error' => $e->getMessage()]);

            return $this->error('Gagal menghapus memo.', 500);
        }
    }

    /**
     * Ganti seluruh daftar hadir memo.
     *
     * @param  array<int, array<string, mixed>>  $attendees
     */
    private function syncAttendees(Memo $memo, array $attendees): void
    {
        $memo->attendees()->delete();

        $rows = collect($attendees)->map(fn (array $a): array => [
            'name'               => $a['name'],
            'agency_or_position' => $a['agency_or_position'] ?? null,
            'source'             => $a['source'] ?? AttendeeSource::Manual->value,
        ])->all();

        if ($rows !== []) {
            $memo->attendees()->createMany($rows);
        }
    }

    /**
     * True bila jam selesai tidak setelah jam mulai (keduanya terisi, format HH:MM atau HH:MM:SS).
     * Rapat yang melewati tengah malam tidak didukung.
     */
    private function endNotAfterStart(?string $start, ?string $end): bool
    {
        if ($start === null || $start === '' || $end === null || $end === '') {
            return false;
        }

        return substr($end, 0, 5) <= substr($start, 0, 5);
    }

    /**
     * Cuplikan teks polos dari ringkasan HTML (untuk tampilan daftar).
     */
    private function excerpt(?string $html, int $limit = 160): ?string
    {
        if ($html === null || trim($html) === '') {
            return null;
        }

        $spaced = preg_replace('/<\/(p|li|h[1-6]|div|tr|td|th)>|<br\s*\/?>/i', ' ', $html) ?? $html;
        $text   = html_entity_decode(strip_tags($spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text   = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $text === '' ? null : Str::limit($text, $limit);
    }
}