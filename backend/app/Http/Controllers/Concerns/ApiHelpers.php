<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Memo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Format respons API yang konsisten dan pembatasan akses memo.
 */
trait ApiHelpers
{
    /**
     * Respons sukses: success, message, data, errors.
     */
    protected function success(mixed $data = null, string $message = 'Berhasil.', int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data'    => $data,
            'errors'  => null,
        ], $status);
    }

    /**
     * Respons gagal: success=false.
     */
    protected function error(string $message, int $status = 400, mixed $errors = null): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'data'    => null,
            'errors'  => $errors,
        ], $status);
    }

    /**
     * Admin melihat semua memo; pengguna lain hanya memo miliknya.
     *
     * @return Builder<Memo>
     */
    protected function accessibleMemos(Request $request): Builder
    {
        $query = Memo::query();
        $user  = $request->user();

        if ($user === null || ! $user->isAdmin()) {
            $query->where('user_id', $user?->id);
        }

        return $query;
    }

    /**
     * Cari memo yang boleh diakses pengguna, atau null bila tidak ada.
     */
    protected function findMemo(Request $request, string $id): ?Memo
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        return $this->accessibleMemos($request)->whereKey($id)->first();
    }
}