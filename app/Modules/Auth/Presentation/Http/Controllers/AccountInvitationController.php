<?php

namespace App\Modules\Auth\Presentation\Http\Controllers;

use App\Actions\Auth\CompleteInvitation;
use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Symfony\Component\HttpFoundation\Response;

final class AccountInvitationController extends Controller
{
    use PasswordValidationRules;

    public function __construct(private readonly CompleteInvitation $completeInvitation) {}

    public function create(Request $request, string $token): Response
    {
        $user = $this->findValidUser((string) $request->query('email'), $token);

        if (! $user instanceof User || ! in_array($user->invitation_status, ['pending', 'sent', 'failed'], true)) {
            return response()->view('pages::auth.invalid-link', [], Response::HTTP_GONE);
        }

        return $this->renderForUser($user, 'pages::auth.account-invitation', [
            'token' => $token,
            'email' => $user->email,
        ]);
    }

    public function store(Request $request, string $token): Response
    {
        $user = $this->resolveUser((string) $request->input('email'), $token);

        return $this->withUserLocale($user, function () use ($request, $token, $user): Response {
            $data = $request->validate([
                'email' => ['required', 'email'],
                'password' => $this->passwordRules(),
                'password_confirmation' => ['required', 'string'],
            ]);
            DB::transaction(function () use ($data, $token, $user): void {
                $locked = User::query()->lockForUpdate()->findOrFail($user->id);
                abort_unless(in_array($locked->invitation_status, ['pending', 'sent', 'failed'], true), 404);
                abort_unless(Password::broker(config('fortify.passwords'))->tokenExists($locked, $token), 404);

                $this->completeInvitation->complete($locked, $data);

                Password::broker(config('fortify.passwords'))->deleteToken($locked);
            });

            $request->session()->put('account_invitation.accepted_email', $user->email);

            return redirect()->route('account.invitation.accepted');
        });
    }

    public function accepted(Request $request): Response
    {
        $email = $request->session()->get('account_invitation.accepted_email');
        abort_unless(is_string($email) && $email !== '', 404);

        $user = User::query()->where('email', $email)->first();
        abort_unless($user instanceof User, 404);

        return $this->renderForUser($user, 'pages::auth.account-invitation-success', [
            'email' => $user->email,
        ]);
    }

    private function findValidUser(string $email, string $token): ?User
    {
        $user = Password::broker(config('fortify.passwords'))->getUser([
            'email' => mb_strtolower(trim($email)),
        ]);

        if (! $user instanceof User || ! Password::broker(config('fortify.passwords'))->tokenExists($user, $token)) {
            return null;
        }

        return $user;
    }

    private function resolveUser(string $email, string $token): User
    {
        $user = $this->findValidUser($email, $token);
        abort_unless($user instanceof User, 404);

        return $user;
    }

    /** @param array<string, mixed> $data */
    private function renderForUser(User $user, string $view, array $data): Response
    {
        return $this->withUserLocale($user, fn (): Response => response(view($view, $data)->render()));
    }

    /** @param Closure(): Response $callback */
    private function withUserLocale(User $user, Closure $callback): Response
    {
        $previousLocale = App::getLocale();
        App::setLocale($user->preferredLocale());

        try {
            return $callback();
        } finally {
            App::setLocale($previousLocale);
        }
    }
}
