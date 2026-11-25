<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use App\Models\User;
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
