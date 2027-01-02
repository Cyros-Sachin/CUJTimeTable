<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Pages;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;

class PageController
{
    public function home(Request $request): void
    {
        $user = Auth::user();
        if (!$user) {
            Response::redirect('/login');
        }
        if ((int) $user['must_change_password'] === 1) {
            Response::redirect('/change-password');
        }
        Response::redirect('/dashboard');
    }

    public function login(Request $request): void
    {
        $user = Auth::user();
        if ($user) {
            Response::redirect((int) $user['must_change_password'] === 1 ? '/change-password' : '/dashboard');
        }
        Response::html(View::render('login', ['pageTitle' => 'Login'], false));
    }

    public function changePassword(Request $request): void
    {
        $user = Auth::user();
        if (!$user) {
            Response::redirect('/login');
        }
        Response::html(View::render('change-password', ['pageTitle' => 'Change Password', 'forced' => (int) $user['must_change_password'] === 1], false));
    }

    /** Any screen listed in Pages that needs nothing more than a logged-in user of the right role. */
    public function page(string $key, array $data = []): void
    {
        $user = self::requirePageLogin();
        $page = Pages::get($key);
        if (!in_array($user['role'], $page['roles'], true)) {
            Response::forbiddenPage();
        }
        $page = array_merge($page, $data['page'] ?? []);
        unset($data['page']);
        Response::html(View::render($page['view'], ['page' => $page, 'pageTitle' => $page['title'], 'user' => $user] + $data));
    }

    public function entryForm(Request $request, array $params): void
    {
        $entryId = $params['id'] ?? null;
        $this->page('paper-add', [
            'entryId' => $entryId,
            'page' => $entryId ? ['title' => 'Edit paper', 'hint' => 'Change the details and save.'] : [],
        ]);
    }

    public function admin(Request $request, array $params): void
    {
        $key = 'setup-' . ($params['tab'] ?? '');
        if (!isset(Pages::all()[$key])) {
            self::requirePageLogin();
            Response::redirect('/admin');
        }
        $this->page($key);
    }

    public function logout(Request $request): void
    {
        Auth::logout();
        Response::redirect('/login');
    }

    private static function requirePageLogin(): array
    {
        $user = Auth::user();
        if (!$user) {
            Response::redirect('/login');
        }
        if ((int) $user['must_change_password'] === 1) {
            Response::redirect('/change-password');
        }
        return $user;
    }
}
