<?php

namespace App\Http\Controllers;

use App\Mail\EmailLoginCodeMail;
use App\Mail\EmailPasswordResetCodeMail;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * 登录
     * POST /api/auth/login
     */
    public function login(Request $request)
    {
        // ① 验证输入
        $credentials = $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);

        // ② 尝试登录：验证邮箱+密码，成功返回 token，失败返回 false
        if (! $token = auth('api')->attempt($credentials)) {
            return response()->json([
                'code'    => 401,
                'message' => '邮箱或密码错误',
                'data'    => null,
            ], 401);
        }

        // ③ 成功：发 token + 用户信息
        return response()->json([
            'code'    => 200,
            'message' => '登录成功',
            'data'    => [
                'token' => $token,
                'user'  => auth('api')->user(),
            ],
        ]);
    }

    public function register(Request $request)
    {
        $credentials = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:6|confirmed',
        ]);

        $user = User::create([
            'name'     => $credentials['name'],
            'email'    => $credentials['email'],
            'password' => Hash::make($credentials['password']),
        ]);

        $token = auth('api')->login($user);

        return response()->json([
            'code'    => 200,
            'message' => '注册成功',
            'data'    => [
                'token' => $token,
                'user'  => $user,
            ],
        ]);
    }

    /**
     * 发送邮箱登录验证码（6 位数字，5 分钟有效，60 秒发送冷却）
     * POST /api/auth/email-code/send
     */
    public function sendEmailCode(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|string|email|max:255',
        ]);

        $email = strtolower(trim($data['email']));
        $cooldownKey = "auth:email_code:cooldown:{$email}";
        $payloadKey = "auth:email_code:payload:{$email}";

        $cooldownUntil = Cache::get($cooldownKey);
        if (is_numeric($cooldownUntil) && (int) $cooldownUntil > time()) {
            $retryAfter = (int) $cooldownUntil - time();

            return response()->json([
                'code'    => 429,
                'message' => "发送过于频繁，请 {$retryAfter} 秒后再试",
                'data'    => ['retry_after' => $retryAfter],
            ], 429);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        try {
            Mail::to($email)->send(new EmailLoginCodeMail($code, 5));
        } catch (\Throwable $e) {
            Log::error('Send email login code failed', [
                'email' => $email,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'code'    => 500,
                'message' => '验证码邮件发送失败，请检查邮箱或稍后重试',
                'data'    => null,
            ], 500);
        }

        $expiresAt = time() + 300;
        $cooldownAt = time() + 60;

        Cache::put($payloadKey, [
            'hash'       => Hash::make($code),
            'attempts'   => 0,
            'expires_at' => $expiresAt,
        ], now()->addSeconds(300));

        Cache::put($cooldownKey, $cooldownAt, now()->addSeconds(60));

        return response()->json([
            'code'    => 200,
            'message' => '验证码已发送至邮箱，5 分钟内有效',
            'data'    => [
                'expires_in' => 300,
                'cooldown'   => 60,
            ],
        ]);
    }

    /**
     * 邮箱验证码登录（未注册邮箱验证通过后自动注册并登录）
     * POST /api/auth/login-by-code
     */
    public function loginByCode(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|string|email|max:255',
            'code'  => ['required', 'string', 'regex:/^\d{6}$/'],
        ]);

        $email = strtolower(trim($data['email']));
        $payloadKey = "auth:email_code:payload:{$email}";
        $payload = Cache::get($payloadKey);

        if (! is_array($payload) || empty($payload['hash']) || (int) ($payload['expires_at'] ?? 0) <= time()) {
            return response()->json([
                'code'    => 422,
                'message' => '验证码不存在或已过期，请重新获取',
                'data'    => null,
            ], 422);
        }

        if (! Hash::check($data['code'], (string) $payload['hash'])) {
            $attempts = (int) ($payload['attempts'] ?? 0) + 1;
            if ($attempts >= 5) {
                Cache::forget($payloadKey);

                return response()->json([
                    'code'    => 422,
                    'message' => '验证码错误次数过多，已失效，请重新获取',
                    'data'    => null,
                ], 422);
            }

            $remainingSec = max(1, (int) $payload['expires_at'] - time());
            $payload['attempts'] = $attempts;
            Cache::put($payloadKey, $payload, now()->addSeconds($remainingSec));
            $left = 5 - $attempts;

            return response()->json([
                'code'    => 422,
                'message' => "验证码错误，还可尝试 {$left} 次",
                'data'    => ['attempts_left' => $left],
            ], 422);
        }

        Cache::forget($payloadKey);

        $isNewUser = false;
        $user = User::where('email', $email)->first();

        if (! $user) {
            $isNewUser = true;
            $prefix = trim((string) strstr($email, '@', true));
            $name = $prefix !== '' ? mb_substr($prefix, 0, 32) : 'Mosic用户';

            $user = User::create([
                'name'     => $name,
                'email'    => $email,
                'password' => Hash::make(Str::random(32)),
            ]);
        }

        if (! $user->email_verified_at) {
            $user->email_verified_at = now();
            $user->save();
        }

        $token = auth('api')->login($user);

        return response()->json([
            'code'    => 200,
            'message' => $isNewUser ? '验证成功，已自动注册并登录' : '登录成功',
            'data'    => [
                'token'       => $token,
                'user'        => $user->fresh(),
                'is_new_user' => $isNewUser,
            ],
        ]);
    }

    /**
     * 发送重置密码邮箱验证码（仅限已注册邮箱，60 秒冷却、5 分钟有效）。
     * POST /api/auth/password/send-code
     */
    public function sendResetPasswordCode(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|email|max:255',
        ]);

        $email = strtolower(trim($data['email']));

        if (! User::where('email', $email)->exists()) {
            return response()->json([
                'code'    => 404,
                'message' => '该邮箱尚未注册，请检查邮箱或使用验证码登录自动注册',
                'data'    => null,
            ], 404);
        }

        $cooldownKey = "auth:pwd_reset:cooldown:{$email}";
        $payloadKey = "auth:pwd_reset:payload:{$email}";

        $cooldownUntil = (int) Cache::get($cooldownKey, 0);
        if ($cooldownUntil > time()) {
            $wait = $cooldownUntil - time();
            return response()->json([
                'code'    => 429,
                'message' => "发送过于频繁，请 {$wait} 秒后再试",
                'data'    => ['retry_after' => $wait],
            ], 429);
        }

        $ttlMinutes = 5;
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = time() + $ttlMinutes * 60;

        Cache::put($payloadKey, [
            'hash'       => Hash::make($code),
            'attempts'   => 0,
            'expires_at' => $expiresAt,
        ], now()->addMinutes($ttlMinutes));

        Cache::put($cooldownKey, time() + 60, now()->addSeconds(60));

        try {
            Mail::to($email)->send(new EmailPasswordResetCodeMail($code, $ttlMinutes));
        } catch (\Throwable $e) {
            Cache::forget($payloadKey);
            Cache::forget($cooldownKey);
            Log::error('Password reset code email send failed', ['email' => $email, 'error' => $e->getMessage()]);

            return response()->json([
                'code'    => 500,
                'message' => '重置验证码邮件发送失败，请稍后重试',
                'data'    => null,
            ], 500);
        }

        return response()->json([
            'code'    => 200,
            'message' => '重置密码验证码已发送至您的邮箱，5 分钟内有效',
            'data'    => [
                'expires_in' => $ttlMinutes * 60,
                'cooldown'   => 60,
            ],
        ]);
    }

    /**
     * 通过邮箱验证码重置登录密码。
     * POST /api/auth/password/reset
     */
    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'email'    => 'required|email|max:255',
            'code'     => 'required|digits:6',
            'password' => 'required|string|min:6|confirmed',
        ]);

        $email = strtolower(trim($data['email']));
        $payloadKey = "auth:pwd_reset:payload:{$email}";
        $payload = Cache::get($payloadKey);

        if (! is_array($payload) || empty($payload['hash']) || (int) ($payload['expires_at'] ?? 0) <= time()) {
            return response()->json([
                'code'    => 422,
                'message' => '验证码不存在或已过期，请重新获取',
                'data'    => null,
            ], 422);
        }

        if (! Hash::check($data['code'], (string) $payload['hash'])) {
            $attempts = (int) ($payload['attempts'] ?? 0) + 1;
            if ($attempts >= 5) {
                Cache::forget($payloadKey);

                return response()->json([
                    'code'    => 422,
                    'message' => '验证码错误次数过多，已失效，请重新获取',
                    'data'    => null,
                ], 422);
            }

            $remainingSec = max(1, (int) $payload['expires_at'] - time());
            $payload['attempts'] = $attempts;
            Cache::put($payloadKey, $payload, now()->addSeconds($remainingSec));
            $left = 5 - $attempts;

            return response()->json([
                'code'    => 422,
                'message' => "验证码错误，还可尝试 {$left} 次",
                'data'    => ['attempts_left' => $left],
            ], 422);
        }

        $user = User::where('email', $email)->first();
        if (! $user) {
            Cache::forget($payloadKey);

            return response()->json([
                'code'    => 404,
                'message' => '该邮箱对应账号不存在',
                'data'    => null,
            ], 404);
        }

        $user->password = Hash::make($data['password']);
        $user->save();
        Cache::forget($payloadKey);

        return response()->json([
            'code'    => 200,
            'message' => '密码已重置，请使用新密码登录',
            'data'    => null,
        ]);
    }

    /**
     * 当前登录用户
     * GET /api/auth/me
     */
    public function me()
    {
        return response()->json([
            'code'    => 200,
            'message' => 'ok',
            'data'    => auth('api')->user(),
        ]);
    }

    /** 修改当前用户资料；变更登录邮箱需验证当前密码。 */
    public function updateProfile(Request $request)
    {
        $user = auth('api')->user();
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'current_password' => 'nullable|string',
            'avatar' => ['sometimes', 'nullable', 'string', Rule::in([
                '/avatars/user-lin.png', '/avatars/member-chen.png',
                '/avatars/白发老奶奶.png', '/avatars/白发老爷爷.png', '/avatars/白发眼镜男士.png',
                '/avatars/棒球帽男孩.png', '/avatars/短发男孩.png', '/avatars/短发女士.png',
                '/avatars/发髻女士_2.png', '/avatars/发髻女士.png', '/avatars/卷发眼镜男士.png',
                '/avatars/刘海女孩.png', '/avatars/双丸子头女孩.png', '/avatars/眼镜男士.png',
                '/avatars/运动男孩.png', '/avatars/长发女士_2.png', '/avatars/长发女士.png',
            ])],
        ]);

        if (isset($data['email']) && $data['email'] !== $user->email) {
            if (!Hash::check($data['current_password'] ?? '', $user->password)) {
                throw ValidationException::withMessages(['current_password' => ['修改邮箱需要填写正确的当前密码']]);
            }
            $user->email = $data['email'];
            $user->email_verified_at = null;
        }
        if (isset($data['name'])) {
            $user->name = $data['name'];
        }
        if (array_key_exists('avatar', $data)) {
            $user->avatar = $data['avatar'];
        }
        $user->save();

        return response()->json(['code' => 200, 'message' => '个人资料已更新', 'data' => $user->fresh()]);
    }

    public function logout()
    {
        auth('api')->logout();   // 让当前 token 失效
        return response()->json([
            'code'    => 200,
            'message' => '已退出登录',
            'data'    => null,
        ]);
    }

    public function refresh()
    {
        return response()->json([
            'code'    => 200,
            'message' => 'token 已刷新',
            'data'    => [
                'token' => auth('api')->refresh(),
            ],
        ]);
    }
}
