<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\AuthService;

/**
 * Authentication REST controller.
 */
final class AuthController
{
    private AuthService $auth;

    public function __construct()
    {
        $this->auth = new AuthService();
    }

    /**
     * POST /api/auth/login
     */
    public function login(Request $request): Response
    {
        $validator = new Validator($request->all(), [
            'email'    => 'required|email',
            'password' => 'required|string|min:1',
        ]);

        if ($validator->fails()) {
            return Response::validationError($validator->errors());
        }

        try {
            $result = $this->auth->login(
                $request->input('email'),
                $request->input('password'),
                $request->getAttribute('tenant_id'),
            );

            return Response::ok($result, 'Login successful');
        } catch (\RuntimeException $e) {
            $code = $e->getCode() >= 400 ? $e->getCode() : 401;
            return Response::error($e->getMessage(), $code);
        }
    }

    /**
     * POST /api/v1/auth/verify-supervisor
     *
     * Verify that the supplied credentials belong to a user of authority
     * (admin/manager). Used by the UI to unlock protected fields such as
     * backdated transaction dates. The override is re-verified server-side
     * on the actual write, so this is a convenience check only.
     */
    public function verifySupervisor(Request $request): Response
    {
        try {
            $supervisor = (new \App\Services\SupervisorAuthService())->verify(
                $request->input('email'),
                $request->input('password'),
            );
            return Response::ok($supervisor, 'Authorized');
        } catch (\RuntimeException $e) {
            $code = (int) $e->getCode();
            return Response::error($e->getMessage(), $code >= 400 ? $code : 403);
        }
    }

    /**
     * POST /api/auth/register
     */
    public function register(Request $request): Response
    {
        $validator = new Validator($request->all(), [
            'email'      => 'required|email|max:255',
            'password'   => 'required|string|min:8|max:128',
            'first_name' => 'required|string|max:100',
            'last_name'  => 'required|string|max:100',
        ]);

        if ($validator->fails()) {
            return Response::validationError($validator->errors());
        }

        try {
            $data = $validator->validated();
            $data['tenant_id'] = $request->getAttribute('tenant_id');
            $data['role']      = 'member'; // New registrations always get member role

            $result = $this->auth->register($data);

            return Response::created($result, 'Registration successful');
        } catch (\RuntimeException $e) {
            $code = $e->getCode() >= 400 ? $e->getCode() : 400;
            return Response::error($e->getMessage(), $code);
        }
    }

    /**
     * POST /api/auth/refresh
     */
    public function refresh(Request $request): Response
    {
        $validator = new Validator($request->all(), [
            'refresh_token' => 'required|string',
        ]);

        if ($validator->fails()) {
            return Response::validationError($validator->errors());
        }

        try {
            $result = $this->auth->refresh($request->input('refresh_token'));
            return Response::ok($result, 'Token refreshed');
        } catch (\RuntimeException $e) {
            $code = $e->getCode() >= 400 ? $e->getCode() : 401;
            return Response::error($e->getMessage(), $code);
        }
    }

    /**
     * POST /api/auth/logout
     */
    public function logout(Request $request): Response
    {
        $userId = $request->getAttribute('user_id');

        if ($userId === null) {
            return Response::error('Not authenticated', 401);
        }

        $this->auth->logout($userId);

        return Response::ok(null, 'Logged out successfully');
    }

    /**
     * POST /api/auth/change-password
     */
    public function changePassword(Request $request): Response
    {
        $userId = $request->getAttribute('user_id');
        if (!$userId) {
            return Response::error('Not authenticated', 401);
        }

        $validator = new Validator($request->all(), [
            'current_password' => 'required|string',
            'new_password'     => 'required|string|min:8|max:128',
        ]);

        if ($validator->fails()) {
            return Response::validationError($validator->errors());
        }

        try {
            $this->auth->changePassword(
                $userId,
                $request->input('current_password'),
                $request->input('new_password'),
            );
            return Response::ok(null, 'Password changed successfully. Please log in again.');
        } catch (\RuntimeException $e) {
            $code = (int) $e->getCode();
            return Response::error($e->getMessage(), $code >= 400 ? $code : 400);
        }
    }

    /**
     * POST /api/auth/forgot-password
     */
    public function forgotPassword(Request $request): Response
    {
        $validator = new Validator($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return Response::validationError($validator->errors());
        }

        $result = $this->auth->forgotPassword(
            $request->input('email'),
            $request->getAttribute('tenant_id'),
        );

        return Response::ok($result);
    }

    /**
     * GET /api/v1/auth/me — the signed-in user's own record.
     */
    public function me(Request $request): Response
    {
        $db = \App\Core\Database::getInstance();
        $user = $db->fetchOne('SELECT * FROM users WHERE id = ? AND tenant_id = ?', [(string) $request->getAttribute('user_id'), $db->getTenantId()]);
        if ($user === null) {
            return Response::error('User not found', 404);
        }
        return Response::ok($this->publicUser($user));
    }

    /**
     * PUT /api/v1/auth/me — a user updates their own contact details.
     * Name, member number, email and role are changed by staff only.
     */
    public function updateMe(Request $request): Response
    {
        $db = \App\Core\Database::getInstance();
        $userId = (string) $request->getAttribute('user_id');
        $limits = ['phone' => 20, 'address_line_1' => 255, 'address_line_2' => 255, 'city' => 100, 'state' => 2, 'zip_code' => 10];
        $set = []; $params = [];
        foreach ($limits as $field => $max) {
            if ($request->has($field)) {
                $value = trim((string) $request->input($field, ''));
                if (mb_strlen($value) > $max) {
                    return Response::error(ucfirst(str_replace('_', ' ', $field)) . " must be {$max} characters or fewer.", 422);
                }
                $set[] = "`{$field}` = ?";
                $params[] = $value === '' ? null : $value;
            }
        }
        if ($set) {
            $params[] = $userId; $params[] = $db->getTenantId();
            $db->query('UPDATE users SET ' . implode(', ', $set) . ', updated_at = NOW() WHERE id = ? AND tenant_id = ?', $params);
        }
        return $this->me($request);
    }

    /**
     * GET /api/v1/auth/branding — the credit union's name, colours and logo,
     * for any signed-in user (the member portal shows them).
     */
    public function branding(Request $request): Response
    {
        $db = \App\Core\Database::getInstance();
        $tenantId = $db->getTenantId();
        $out = ['name' => (string) ($db->fetchColumn('SELECT name FROM tenants WHERE id = ?', [$tenantId]) ?: ''),
                'primary_color' => null, 'secondary_color' => null, 'logo_url' => null];
        try {
            $rows = $db->fetchAll("SELECT setting_key, setting_value FROM tenant_settings WHERE tenant_id = ? AND setting_key LIKE 'branding\\_%'", [$tenantId]);
            foreach ($rows as $row) {
                $key = substr((string) $row['setting_key'], 9);
                $decoded = json_decode((string) $row['setting_value'], true);   // values are stored JSON-encoded
                $value = trim(is_string($decoded) ? $decoded : (string) $row['setting_value']);
                if ($value === '') { continue; }
                if ($key === 'name' || $key === 'credit_union_name') { $out['name'] = $value; }
                elseif (in_array($key, ['primary_color', 'secondary_color'], true) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $value)) { $out[$key] = $value; }
                elseif ($key === 'logo_url' && preg_match('#^(https://|/)[^\s"\'<>]+$#', $value)) { $out['logo_url'] = $value; }
            }
        } catch (\Throwable) {
            // no settings table yet: the tenant name alone is enough
        }
        return Response::ok($out);
    }

    /** A user record without secrets. */
    private function publicUser(array $user): array
    {
        unset($user['password_hash'], $user['two_factor_secret'], $user['failed_login_attempts'], $user['locked_until'], $user['last_failed_login_at']);
        return $user;
    }
}
