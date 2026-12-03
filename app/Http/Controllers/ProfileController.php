<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $userId = $request->user()->getKey();

        DB::transaction(function () use ($userId): void {
            $user = User::whereKey($userId)->lockForUpdate()->firstOrFail();

            $hasPendingCheckout = $user->orders()
                ->whereNotNull('checkout_attempt_id')
                ->where('payment_status', 'pending')
                ->exists();

            if ($hasPendingCheckout) {
                throw ValidationException::withMessages([
                    'checkout' => 'A checkout is still awaiting payment confirmation. Please try again after it is resolved.',
                ])->errorBag('userDeletion');
            }
            $paidOrders = $user->orders()->where('payment_status', 'paid');

            (clone $paidOrders)
                ->whereIn('status', ['delivered', 'canceled'])
                ->update([
                    'user_id' => null,
                    'receiver_name' => null,
                    'receiver_address' => null,
                    'receiver_phone' => null,
                ]);

            $remainingPaidOrder = $paidOrders->lockForUpdate()->first(['id']);

            if ($remainingPaidOrder !== null) {
                throw ValidationException::withMessages([
                    'checkout' => 'A paid order is still being fulfilled. Please try again after it is delivered or canceled.',
                ])->errorBag('userDeletion');
            }
            $user->delete();
        }, 3);

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
