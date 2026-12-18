<?php

namespace App\Http\Controllers;

use App\Models\InvitationGuest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class InvitationGuestController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/InvitationGuests', [
            'guests' => InvitationGuest::query()
                ->select(['id', 'name', 'salutation', 'slug', 'checked_in_at'])
                ->orderBy('name')
                ->orderBy('id')
                ->get()
                ->map(fn (InvitationGuest $guest): array => [
                    ...$this->guestData($guest),
                    'deleteUrl' => route('invitation-guests.destroy', $guest->id),
                ]),
            'storeUrl' => route('invitation-guests.store'),
            'dashboardUrl' => route('admin.dashboard'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validateGuest($request);
        $slug = Str::limit(Str::slug($validated['name']), 160, '') ?: 'tamu';
        $attributes = [
            ...Arr::only($validated, ['name', 'salutation']),
            'checked_in_at' => $validated['present'] ? now() : null,
        ];

        $guest = InvitationGuest::query()->createOrFirst(['slug' => $slug], $attributes);
        if (! $guest->wasRecentlyCreated) {
            InvitationGuest::query()->create([
                ...$attributes,
                'slug' => $slug.'-'.Str::lower((string) Str::ulid()),
            ]);
        }

        return to_route('invitation-guests.index')->with('success', 'Tamu ditambahkan.');
    }

    public function show(InvitationGuest $guest): Response
    {
        return Inertia::render('Admin/InvitationGuestCheckIn', [
            'guest' => $this->guestData($guest),
            'checkInUrl' => route('invitation-guests.check-in', $guest),
            'indexUrl' => route('invitation-guests.index'),
        ]);
    }

    public function update(Request $request, InvitationGuest $guest): RedirectResponse
    {
        $validated = $this->validateGuest($request);

        DB::transaction(function () use ($guest, $validated): void {
            $currentGuest = InvitationGuest::query()->lockForUpdate()->findOrFail($guest->getKey());
            $currentGuest->update([
                ...Arr::only($validated, ['name', 'salutation']),
                'checked_in_at' => $validated['present'] ? ($currentGuest->checked_in_at ?? now()) : null,
            ]);
        }, 3);

        return to_route('invitation-guests.index')->with('success', 'Data tamu diperbarui.');
    }

    public function destroy(InvitationGuest $guest): RedirectResponse
    {
        $guest->delete();

        return to_route('invitation-guests.index')->with('success', 'Tamu dihapus.');
    }

    public function checkIn(InvitationGuest $guest): JsonResponse
    {
        InvitationGuest::query()
            ->whereKey($guest->getKey())
            ->whereNull('checked_in_at')
            ->update(['checked_in_at' => now()]);

        return response()->json([
            'checkedInAt' => $guest->refresh()->checked_in_at?->toIso8601String(),
        ]);
    }

    /**
     * @return array{name: string, salutation?: ?string, present: bool}
     */
    private function validateGuest(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'salutation' => ['nullable', 'string', 'max:80'],
            'present' => ['required', 'boolean'],
        ], [
            'name.required' => 'Masukkan nama tamu.',
            'name.string' => 'Nama tamu harus berupa teks.',
            'name.max' => 'Nama tamu maksimal 160 karakter.',
            'salutation.string' => 'Kata sapaan harus berupa teks.',
            'salutation.max' => 'Kata sapaan maksimal 80 karakter.',
            'present.required' => 'Pilih status kehadiran.',
            'present.boolean' => 'Pilih status kehadiran yang tersedia.',
        ]);
    }

    /**
     * @return array{id: int, name: string, salutation: ?string, checkedInAt: ?string, url: string}
     */
    private function guestData(InvitationGuest $guest): array
    {
        return [
            'id' => $guest->id,
            'name' => $guest->name,
            'salutation' => $guest->salutation,
            'checkedInAt' => $guest->checked_in_at?->toIso8601String(),
            'url' => route('invitation-guests.show', $guest),
        ];
    }
}
