<?php

namespace App\Http\Controllers;

use App\Exceptions\SupabaseException;
use App\Http\Requests\DestroyFridgeRequest;
use App\Http\Requests\JoinHouseholdRequest;
use App\Http\Requests\LeaveHouseholdRequest;
use App\Http\Requests\RemoveMemberRequest;
use App\Http\Requests\StoreFridgeRequest;
use App\Http\Requests\StoreHouseholdRequest;
use App\Http\Requests\UpdateEmailRemindersRequest;
use App\Http\Requests\UpdateFridgeRequest;
use App\Http\Requests\UpdateHouseholdCapacityRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Services\HouseholdService;
use App\Services\SupabaseService;
use App\Support\HouseholdMembers;
use App\Support\SupabaseSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Buat rumah baru atau gabung lewat kode undangan.
 */
class HouseholdController extends Controller
{
    public function __construct(private HouseholdService $households) {}

    public function setup(Request $request): View
    {
        // Kode dari link undangan (?kode=ARFRG7) mengisi kotak kode; yang formatnya salah diabaikan.
        $code = strtoupper((string) $request->query('kode', ''));

        return view('household.setup', [
            'authUser' => SupabaseSession::user(),
            'inviteCode' => preg_match('/^[A-HJKMNP-Z2-9]{6}$/', $code) ? $code : '',
            'presets' => HouseholdService::CAPACITY_PRESETS,
            'defaultCapacity' => HouseholdService::DEFAULT_CAPACITY,
        ]);
    }

    public function store(StoreHouseholdRequest $request): RedirectResponse
    {
        $capacity = $request->filled('fridge_capacity') ? (int) $request->validated('fridge_capacity') : null;

        try {
            $household = $this->households->create(
                (string) SupabaseSession::accessToken(),
                $request->validated('name'),
                $capacity,
            );
        } catch (SupabaseException) {
            return back()->withInput()->withErrors(['name' => 'Rumah belum bisa dibuat. Coba lagi sebentar.']);
        }

        SupabaseSession::setHousehold($household);

        return redirect()->route('dashboard')->with('status', "Rumah {$household['name']} dibuat. Bagikan kode {$household['invite_code']} ke teman serumah.");
    }

    public function join(JoinHouseholdRequest $request): RedirectResponse
    {
        try {
            $household = $this->households->join(
                (string) SupabaseSession::accessToken(),
                (string) SupabaseSession::user()['id'],
                $request->validated('invite_code'),
            );
        } catch (SupabaseException $e) {
            $message = $e->errorCode === 'P0002'
                ? 'Kode undangan tidak ditemukan. Cek lagi ke pemilik rumah.'
                : 'Belum bisa bergabung. Coba lagi sebentar.';

            return back()->withErrors(['invite_code' => $message]);
        }

        SupabaseSession::setHousehold($household);
        HouseholdMembers::forget($household['id']);

        return redirect()->route('dashboard')->with('status', "Kamu bergabung ke {$household['name']}.");
    }

    public function leave(LeaveHouseholdRequest $request): RedirectResponse
    {
        $household = SupabaseSession::household();

        try {
            $this->households->leave((string) SupabaseSession::accessToken(), $household['id'], (string) SupabaseSession::user()['id']);
        } catch (SupabaseException) {
            return back()->with('status', 'Belum bisa keluar dari rumah. Coba lagi sebentar.');
        }

        HouseholdMembers::forget($household['id']);
        SupabaseSession::forgetHousehold();

        try {
            $next = $this->households->firstFor((string) SupabaseSession::accessToken(), (string) SupabaseSession::user()['id']);
        } catch (SupabaseException) {
            // Keluarnya sudah berhasil; gagal mencari rumah lain bukan kegagalan keluar.
            $next = null;
        }

        if ($next === null) {
            return redirect()->route('household.setup')->with('status', "Kamu sudah keluar dari {$household['name']}.");
        }

        SupabaseSession::setHousehold($next);

        return redirect()->route('dashboard')->with('status', "Kamu sudah keluar dari {$household['name']}. Sekarang di {$next['name']}.");
    }

    public function removeMember(RemoveMemberRequest $request, string $userId): RedirectResponse
    {
        $household = SupabaseSession::household();

        try {
            $this->households->removeMember((string) SupabaseSession::accessToken(), $household['id'], $userId);
        } catch (SupabaseException) {
            return back()->with('status', 'Anggota belum bisa dikeluarkan. Coba lagi sebentar.');
        }

        // Kode lama sudah tidak berlaku; kosongkan di session agar kode basi tidak tampil bila request berikut gagal.
        SupabaseSession::setHousehold([...$household, 'invite_code' => null]);
        HouseholdMembers::forget($household['id']);

        return back()->with('status', 'Anggota sudah dikeluarkan dan kode undangan diganti. Bagikan kode yang baru.');
    }

    public function updateCapacity(UpdateHouseholdCapacityRequest $request): RedirectResponse
    {
        $household = SupabaseSession::household();
        $capacity = (int) $request->validated('fridge_capacity');

        try {
            $updated = $this->households->updateCapacity(
                (string) SupabaseSession::accessToken(),
                (int) $household['id'],
                $capacity,
            );
        } catch (SupabaseException) {
            return back()->withInput()->with('status', 'Kapasitas kulkas belum bisa diperbarui. Coba lagi sebentar.');
        }

        abort_unless($updated, 403);

        SupabaseSession::setHousehold([
            ...$household,
            'fridge_capacity' => $capacity,
        ]);

        return redirect()->route('household.settings')
            ->with('status', "Kapasitas kulkas diperbarui menjadi {$capacity} bahan.");
    }

    public function updateProfile(UpdateProfileRequest $request, SupabaseService $supabase): RedirectResponse
    {
        $token = (string) SupabaseSession::accessToken();
        $userId = (string) SupabaseSession::user()['id'];
        $name = (string) $request->validated('name');

        try {
            $updated = $supabase->update($token, 'profiles', [
                'id' => "eq.{$userId}",
            ], ['full_name' => $name]);
        } catch (SupabaseException) {
            return back()->withInput()->withErrors(['name' => 'Nama profil belum bisa diperbarui. Coba lagi sebentar.'], 'profile');
        }

        if ($updated === 0) {
            return back()->withInput()->withErrors(['name' => 'Nama profil belum bisa diperbarui.'], 'profile');
        }

        try {
            $supabase->updateUserMetadata($token, ['full_name' => $name]);
        } catch (SupabaseException) {
            // Profil di public.profiles sudah tersimpan; metadata auth akan ikut saat login ulang bila perlu.
        }

        SupabaseSession::setUserName($name);
        if ($householdId = SupabaseSession::household()['id'] ?? null) {
            HouseholdMembers::forget((int) $householdId);
        }

        return redirect()->route('household.settings')->with('status', 'Nama profil berhasil diperbarui.');
    }

    /**
     * Pindah rumah aktif. firstFor memakai token user, jadi rumah yang bukan miliknya tidak terbaca (RLS).
     */
    public function switch(int $household): RedirectResponse
    {
        try {
            $selected = $this->households->firstFor((string) SupabaseSession::accessToken(), (string) SupabaseSession::user()['id'], $household);
        } catch (SupabaseException) {
            return back()->with('status', 'Belum bisa pindah rumah. Coba lagi.');
        }

        abort_unless($selected, 404);

        SupabaseSession::setHousehold($selected);

        return redirect()->route('dashboard')->with('status', "Sekarang di {$selected['name']}.");
    }

    public function storeFridge(StoreFridgeRequest $request): RedirectResponse
    {
        try {
            $this->households->addFridge((string) SupabaseSession::accessToken(), (int) SupabaseSession::household()['id'], trim($request->validated('name')), (int) $request->validated('capacity'));
        } catch (SupabaseException) {
            return back()->withInput()->with('status', 'Kulkas belum bisa ditambah. Coba lagi.');
        }

        return back()->with('status', 'Kulkas ditambah.');
    }

    public function updateFridge(UpdateFridgeRequest $request, int $fridge): RedirectResponse
    {
        try {
            $updated = $this->households->updateFridgeCapacity((string) SupabaseSession::accessToken(), (int) SupabaseSession::household()['id'], $fridge, (int) $request->validated('capacity'));
        } catch (SupabaseException) {
            return back()->with('status', 'Kapasitas belum tersimpan. Coba lagi.');
        }

        abort_unless($updated, 404);

        return back()->with('status', 'Kapasitas kulkas disimpan.');
    }

    public function destroyFridge(DestroyFridgeRequest $request, int $fridge): RedirectResponse
    {
        try {
            $deleted = $this->households->deleteFridge((string) SupabaseSession::accessToken(), (int) SupabaseSession::household()['id'], $fridge);
        } catch (SupabaseException) {
            return back()->with('status', 'Kulkas belum bisa dihapus. Coba lagi.');
        }

        abort_unless($deleted, 404);

        return back()->with('status', 'Kulkas dihapus. Bahannya tetap ada.');
    }

    public function updateEmailReminders(UpdateEmailRemindersRequest $request, SupabaseService $supabase): RedirectResponse
    {
        $enabled = $request->boolean('email_reminders');

        try {
            $updated = $supabase->update((string) SupabaseSession::accessToken(), 'profiles', [
                'id' => 'eq.'.SupabaseSession::user()['id'],
            ], ['email_reminders' => $enabled]);
        } catch (SupabaseException) {
            $updated = 0;
        }

        if ($updated === 0) {
            return back()->with('status', 'Pengaturan pengingat belum tersimpan. Coba lagi.');
        }

        return back()->with('status', $enabled ? 'Pengingat email aktif.' : 'Pengingat email dimatikan.');
    }
}
