<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Throwable;

use App\Http\Utilities;
use App\Exceptions\RecaptchaScoreRejected;
use App\Mail\MessageMail;

class MessageController extends Controller
{
    public function startCheck(Request $request, string $release)
    {
        $ticket = $request->attributes->get('captchaCheck');
        abort_unless(is_string($ticket) && ! $request->user(), 403);
        Session::invalidate();
        Session::regenerateToken();
        Session::put('captchaTicket', $ticket);
        return response()->view('captcha-check', compact('release'))
            ->header('X-Frame-Options', 'DENY');
    }

    public function finishCheck(Request $request, string $release)
    {
        $ticket = $request->attributes->get('captchaCheck');
        abort_unless(is_string($ticket) && Session::pull('captchaTicket') === $ticket
            && ! $request->user(), 403);
        $tokens = ['_token', '_csrf', 'g-recaptcha-response'];
        abort_unless($request->isMethod('post') && ! $request->except($tokens)
            && ! $request->allFiles() && $request->filled($tokens), 422);
        foreach ($tokens as $key) {
            abort_unless(is_string($request->input($key)), 422);
        }
        abort_unless(hash_equals(csrf_token(), $request->input('_token'))
            && Session::get('_csrf') === $request->input('_csrf'), 403);

        // Only one browser may consume this release's ticket. Never create a missing file.
        $file = base_path('.4ro-recaptcha-check');
        abort_if(is_link($file), 409);
        $handle = fopen($file, 'r+');
        abort_unless($handle, 409);
        try {
            abort_unless(flock($handle, LOCK_EX | LOCK_NB) && stream_get_contents($handle) === $ticket, 409);
            $result = $this->send($request);
            $passed = $result->headers->get('X-4RO-Recaptcha') === 'verified'
                && count(Session::get('messageErrors', [])) === 4;
            Session::invalidate();
            $proof = ($passed ? 'ok:' : 'failed:').$ticket;
            rewind($handle);
            abort_unless(fwrite($handle, $proof) === strlen($proof) && fflush($handle), 503);
        } finally {
            fclose($handle);
        }
        return $passed
            ? response('4RO – reCAPTCHA ověřena. Zpráva nebyla odeslána.')
            : response('4RO – reCAPTCHA nebyla potvrzena.', 422);
    }

    public function send(Request $request)
    {
        try {
            Utilities::validateCsrfToken();
            $verified = false;
            if (! Utilities::checkRecaptcha($verified)) {
                Session::flash('messageErrors', [__('Captcha není nastavena')]);
                return redirect(route('index'));
            }

            $messages = [
                'email' => __('Pole :attribute obsahuje neplatnou e-mailovou adresu.'),
                'required' => __('Pole :attribute je vyžadováno.'),
                'max' => __('Pole :attribute přesahuje povolenou délku :max znaků.'),
            ];
            $validator = Validator::make($request->all(), [
                'name' => 'required|string|max:100',
                'email' => 'required|email|max:150',
                'subject' => 'required|string|max:255',
                'message' => 'required|string|max:2000',
            ], $messages);

            if ($validator->fails()) {
                Session::flash('messageErrors', $validator->errors()->all());
                $response = redirect(route('index'));
                if ($verified && $request->isNotFilled(['name', 'email', 'subject', 'message'])) {
                    $response->header('X-4RO-Recaptcha', 'verified');
                }
                return $response;
            }

            // Even a future change in the validation rules cannot send a test message.
            if ($request->routeIs('captchaCheckFinish')) {
                return response('Unexpected contact validation result.', 422);
            }

            $payload = [
                'name' => trim((string) $request->input('name')),
                'email' => trim((string) $request->input('email')),
                'subject' => trim((string) $request->input('subject')),
                'message' => trim((string) $request->input('message')),
            ];

            $ownerMail = env('CTVERO_OWNER_MAIL')
                ?: env('CTVERO_OWNER_EMAIL')
                ?: env('OWNER_MAIL')
                ?: config('CTVERO_OWNER_MAIL')
                ?: config('ctvero.owner_mail')
                ?: config('ctvero.ownerMail');
            if (empty($ownerMail)) {
                $this->storeMessageFallback($payload, $request);
                Session::flash('messageErrors', [__('Kontakt není nastaven. Zkuste později.')]);
                return redirect(route('index'));
            }

            try {
                $msg = new MessageMail(
                    $payload['name'],
                    $payload['email'],
                    $payload['subject'],
                    $payload['message']
                );
                Mail::to($ownerMail)->send($msg);
            } catch (Throwable $mailException) {
                $this->storeLastException($mailException);
                $this->storeLastMailError($mailException);
                $this->storeMessageFallback($payload, $request);
                Session::flash('messageErrors', [__('Zprávu se nepodařilo odeslat, zkuste to prosím později.')]);
                return redirect(route('index'));
            }

            Session::flash('messageSuccess', __('Zpráva byla úspěšně odeslána.'));
            return redirect(route('index'));
        } catch (Throwable $e) {
            Session::flash('messageErrors', [__('Zprávu se nepodařilo odeslat, zkuste to prosím později.')]);
            if ($e instanceof RecaptchaScoreRejected && $request->isNotFilled(['name', 'email', 'subject', 'message'])) {
                return redirect(route('index'))->header('X-4RO-Recaptcha', 'rejected-score');
            }
            if (! $request->routeIs('captchaCheckFinish')) {
                $this->storeLastException($e);
            }
            return redirect(route('index'));
        }
    }

    private function storeLastException(Throwable $exception): void
    {
        $logPath = storage_path('logs/last_exception.txt');
        try {
            $message = $exception->getMessage();
            if ($message === '' || $message === null) {
                $message = sprintf(
                    'code:%s at %s:%s',
                    $exception->getCode(),
                    $exception->getFile(),
                    $exception->getLine()
                );
            }

            $payload = sprintf(
                "class: %s\nmessage: %s\ncode: %s\nlocation: %s:%s\ntrace:\n%s",
                get_class($exception),
                $message,
                $exception->getCode(),
                $exception->getFile(),
                $exception->getLine(),
                $exception->getTraceAsString()
            );
            $payload = substr($payload, 0, 2000);

            @file_put_contents($logPath, $payload);
        } catch (Throwable $logException) {
            // Ignore logging failures to avoid cascading errors.
        }
    }

    private function storeLastMailError(Throwable $exception): void
    {
        $logPath = storage_path('logs/last_mail_error.txt');
        try {
            $message = $exception->getMessage();
            if ($message === '' || $message === null) {
                $message = sprintf(
                    'code:%s at %s:%s',
                    $exception->getCode(),
                    $exception->getFile(),
                    $exception->getLine()
                );
            }

            $message = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[redacted]', $message);
            if ($message === null) {
                $message = '[redacted]';
            }

            $payload = sprintf(
                "class: %s\nmessage: %s\ncode: %s",
                get_class($exception),
                $message,
                $exception->getCode()
            );
            $payload = substr($payload, 0, 500);

            @file_put_contents($logPath, $payload);
        } catch (Throwable $logException) {
            // Ignore logging failures to avoid cascading errors.
        }
    }

    private function storeMessageFallback(array $payload, Request $request): bool
    {
        $logPath = storage_path('app/messages.log');
        try {
            $record = [
                'timestamp' => date(DATE_ATOM),
                'name' => $payload['name'],
                'email' => $payload['email'],
                'subject' => $payload['subject'],
                'message' => $payload['message'],
                'ip' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 200),
            ];
            $line = json_encode($record, JSON_UNESCAPED_UNICODE);
            if ($line === false) {
                return false;
            }
            file_put_contents($logPath, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
            return true;
        } catch (Throwable $e) {
            $this->storeLastException($e);
            return false;
        }
    }
}
