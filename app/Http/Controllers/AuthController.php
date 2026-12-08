<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use App\Models\User;
use App\Support\DeviceSignature;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    // Register user (stores hashed password)
    public function register(Request $request)
    {
        $request->validate([
            'name'     => 'required|string|max:255',
            'user_id'  => 'required|string|max:255|unique:users,user_id',
            'password' => 'required|string|min:6|confirmed', // expects password_confirmation
            'password2' => 'required|string|min:6|confirmed', // second password, expects password2_confirmation
            'role'     => 'nullable|string',
        ]);

        $user = User::create([
            'name'       => $request->name,
            'user_id'    => $request->user_id,
            'email'      => $request->email ?? null,
            'password'   => Hash::make($request->password),
            'password2'  => Hash::make($request->password2),
            'role'       => $request->role ?? 'User',
            'ip_address' => $request->ip(),
        ]);

        // hide password in response
        $user->makeHidden(['password']);

        return response()->json([
            'message' => 'User registered successfully',
            'user'    => $user
        ], 201);
    }

    // Login by user_id + password
    public function login(Request $request)
{
    $request->validate([
        'user_id'  => 'required|string',
        'password' => 'required|string',
        'password2' => 'nullable|string',
        'nonce' => 'nullable|string|max:100',
        'device_key' => 'nullable|string|max:400',
        'device_signature' => 'nullable|string|max:200',
    ]);

    $user = User::where('user_id', $request->user_id)->first();

    if (!$user || !Hash::check($request->password, $user->password)) {
        throw ValidationException::withMessages([
            'user_id' => ['The provided credentials are incorrect.']
        ]);
    }

    // Users with a second password must also enter it correctly.
    // Users without one (not set yet) log in with the first password only.
    if (!empty($user->password2) && !Hash::check((string) $request->password2, $user->password2)) {
        throw ValidationException::withMessages([
            'password2' => ['The second password is incorrect.']
        ]);
    }

    // Device-locked account: the login must be signed by the device it is registered to
    if ($user->device_locked) {
        $this->checkDevice($request, $user);
    }

    // Update IP or login info
    $user->update(['ip_address' => $request->ip()]);

    // Create Sanctum Token
    $token = $user->createToken('auth_token')->plainTextToken;

    // Hide password
    $user->makeHidden(['password']);

    return response()->json([
        'message' => 'Login successful',
        'token'   => $token,
        'user'    => $user
    ]);
}

    /** One-time login challenge (valid 5 minutes, usable once) for device-locked accounts. */
    public function loginNonce()
    {
        $nonce = Str::random(40);
        Cache::put("login_nonce:{$nonce}", true, now()->addMinutes(5));

        return response()->json(['nonce' => $nonce]);
    }

    /**
     * The request must carry a fresh challenge signed with the device's private key. The first
     * successful login after locking registers that device (and signs out every other session);
     * after that only the same device key is accepted.
     */
    private function checkDevice(Request $request, User $user): void
    {
        $refuse = fn () => throw ValidationException::withMessages([
            'user_id' => ['This account can only be used on its registered computer.'],
        ]);

        $nonce = (string) $request->input('nonce');
        $key = (string) $request->input('device_key');
        $signature = (string) $request->input('device_signature');

        if ($nonce === '' || $key === '' || $signature === '' || !Cache::pull("login_nonce:{$nonce}")) {
            $refuse();
        }
        if (!DeviceSignature::verify($key, "{$user->user_id}|{$nonce}", $signature)) {
            $refuse();
        }

        if (empty($user->device_public_key)) {
            $user->forceFill(['device_public_key' => $key, 'device_registered_at' => now()])->save();
            $user->tokens()->delete(); // sessions opened on other devices before the lock end now
        } elseif (!hash_equals($user->device_public_key, $key)) {
            $refuse();
        }
    }
}
