<?php
declare(strict_types=1);

namespace Lms;

/**
 * The HTTP application: route table, guards, CSRF, error handling and security headers.
 * `App::handle()` takes a Request and returns a Response, so the whole site can be tested without a web server.
 */
final class App
{
    public const LEAD_ROLES = 'program_lead,education_lead,operations,admin';
    public const CHAT_ROLES = 'program_lead,education_lead,admin';

    public static function router(): Router
    {
        $r = new Router();
        // Public
        $r->add('GET', '/', [PublicController::class, 'home'], 'public');
        $r->add('GET', '/courses/{slug}', [PublicController::class, 'course'], 'public');
        $r->add('GET', '/help', [PublicController::class, 'help'], 'public');
        $r->add('GET', '/help/ask', [HelpController::class, 'askForm'], 'user');
        $r->add('POST', '/help/ask', [HelpController::class, 'ask'], 'user');
        $r->add('POST', '/api/assistant', [HelpController::class, 'assistant'], 'user');
        $r->add('GET', '/help/requests/{id}', [HelpController::class, 'show'], 'user');
        $r->add('POST', '/help/requests/{id}/reply', [HelpController::class, 'reply'], 'user');
        $r->add('POST', '/help/requests/{id}/close', [HelpController::class, 'close'], 'user');
        $r->add('GET', '/help/{slug}', [PublicController::class, 'helpEntry'], 'public');
        $r->add('GET', '/notifications', [AccountController::class, 'notifications'], 'user');
        $r->add('GET', '/api/notifications', [AccountController::class, 'apiNotifications'], 'user');
        $r->add('GET', '/settings', [AccountController::class, 'settings'], 'user');
        $r->add('POST', '/settings', [AccountController::class, 'save'], 'user');
        $r->add('POST', '/api/push/subscribe', [AccountController::class, 'pushSubscribe'], 'user');
        $r->add('POST', '/api/push/unsubscribe', [AccountController::class, 'pushUnsubscribe'], 'user');
        // Machine-to-machine, authenticated by signature instead of a session (see IntakeController).
        $r->add('POST', '/api/intake/payment', [IntakeController::class, 'payment'], 'public');
        $r->add('GET', '/khan', [CourseworkController::class, 'khan']);
        $r->add('GET', '/graduation', [CourseworkController::class, 'graduation']);
        $r->add('GET', '/week/{n}/pdf', [CourseworkController::class, 'weekPdf']);
        $r->add('GET', '/verify/{code}', [PublicController::class, 'verify'], 'public');
        $r->add('GET', '/verify/{code}/image', [CertificateController::class, 'publicImage'], 'public');
        $r->add('GET', '/signin', [PublicController::class, 'signin'], 'public');
        $r->add('GET', '/staff/signin', [PublicController::class, 'signinStaff'], 'public');
        $r->add('POST', '/auth/session', [PublicController::class, 'session'], 'public');
        $r->add('POST', '/logout', [PublicController::class, 'logout'], 'user');
        $r->add('GET', '/healthz', [PublicController::class, 'health'], 'public');

        // Learner
        $r->add('GET', '/dashboard', [LearnerController::class, 'dashboard']);
        $r->add('GET', '/onboarding', [LearnerController::class, 'onboarding']);
        $r->add('POST', '/onboarding', [LearnerController::class, 'onboardingSave']);
        $r->add('GET', '/week/{n}', [LearnerController::class, 'week']);
        $r->add('GET', '/progress', [LearnerController::class, 'progress']);
        $r->add('POST', '/extension/self', [LearnerController::class, 'extensionSelf']);
        $r->add('POST', '/api/extension/self', [LearnerController::class, 'extensionSelf']);
        $r->add('GET', '/extension/request', [LearnerController::class, 'extensionForm']);
        $r->add('POST', '/extension/request', [LearnerController::class, 'extensionRequest']);
        $r->add('POST', '/certificate-name', [LearnerController::class, 'certificateName']);
        $r->add('GET', '/letters', [LearnerController::class, 'letters']);
        $r->add('POST', '/letters', [LearnerController::class, 'letterRequest']);
        $r->add('GET', '/letters/{id}/pdf', [LetterController::class, 'pdf']);
        $r->add('GET', '/capstone', [CapstoneController::class, 'show']);
        $r->add('POST', '/capstone', [CapstoneController::class, 'submit']);
        $r->add('GET', '/certificate', [CertificateController::class, 'mine']);
        $r->add('GET', '/certificate/file/{kind}', [CertificateController::class, 'file'], 'user');
        $r->add('POST', '/faq/{slug}/feedback', [LearnerController::class, 'faqFeedback'], 'user');

        // Expert sessions and quizzes
        $r->add('GET', '/experts', [ExpertController::class, 'library']);
        $r->add('GET', '/experts/{id}', [ExpertController::class, 'watch']);
        $r->add('POST', '/api/progress/video', [ExpertController::class, 'videoProgress']);
        $r->add('GET', '/quiz/{id}', [ExpertController::class, 'quiz']);
        $r->add('POST', '/quiz/{id}', [ExpertController::class, 'submit']);
        $teach = 'staff:' . self::CHAT_ROLES;
        $r->add('GET', '/lead/experts', [ExpertController::class, 'manage'], $teach);
        $r->add('POST', '/lead/experts', [ExpertController::class, 'create'], $teach);
        $r->add('GET', '/lead/experts/{id}', [ExpertController::class, 'edit'], $teach);
        $r->add('POST', '/lead/experts/{id}', [ExpertController::class, 'update'], $teach);
        $r->add('POST', '/lead/experts/{id}/quiz', [ExpertController::class, 'importQuiz'], $teach);
        $r->add('POST', '/lead/experts/{id}/place', [ExpertController::class, 'place'], $teach);
        $r->add('POST', '/lead/experts/{id}/unplace', [ExpertController::class, 'unplace'], $teach);
        $r->add('POST', '/lead/quiz-attempts/{id}/grade', [ExpertController::class, 'grade'], $teach);

        // Catch-up sessions (learner pages; the calendar file is also open to the team)
        $r->add('GET', '/catchups', [CatchupController::class, 'index']);
        $r->add('GET', '/catchups/{id}', [CatchupController::class, 'show']);
        $r->add('POST', '/catchups/{id}/vote', [CatchupController::class, 'vote']);
        $r->add('POST', '/catchups/{id}/ask', [CatchupController::class, 'ask']);
        $r->add('POST', '/catchups/{id}/rsvp', [CatchupController::class, 'rsvp']);
        $r->add('POST', '/catchups/questions/{id}/upvote', [CatchupController::class, 'upvote']);
        $r->add('GET', '/catchups/{id}/ics', [CatchupController::class, 'ics'], 'user');

        // Chat (learners and staff; access is decided per channel in Chat::canView)
        $r->add('GET', '/chat', [ChatController::class, 'index'], 'user');
        $r->add('GET', '/chat/inbox', [ChatController::class, 'inbox'], 'staff:' . self::CHAT_ROLES);
        $r->add('POST', '/chat/direct', [ChatController::class, 'direct'], 'learner');
        $r->add('GET', '/chat/files/{id}', [ChatController::class, 'file'], 'user');
        $r->add('GET', '/chat/{id}', [ChatController::class, 'show'], 'user');
        $r->add('POST', '/chat/{id}/send', [ChatController::class, 'send'], 'user');
        foreach (['edit', 'delete', 'report'] as $act) {
            $r->add('POST', '/chat/messages/{id}/' . $act, [ChatController::class, $act], 'user');
        }
        foreach (['pin', 'unpin', 'answered'] as $act) {
            $r->add('POST', '/chat/messages/{id}/' . $act, [ChatController::class, $act], 'staff:' . self::CHAT_ROLES);
        }
        $r->add('GET', '/api/chat/poll', [ChatController::class, 'apiPoll'], 'user');
        $r->add('POST', '/api/chat/send', [ChatController::class, 'apiSend'], 'user');
        $r->add('POST', '/api/chat/read', [ChatController::class, 'apiRead'], 'user');
        $r->add('GET', '/api/chat/unread', [ChatController::class, 'apiUnread'], 'user');

        // Program Lead and staff console
        $g = 'staff:' . self::LEAD_ROLES;
        $r->add('GET', '/lead', [LeadController::class, 'today'], $g);
        $r->add('POST', '/lead/tasks/{id}/done', [LeadController::class, 'taskDone'], $g);
        $r->add('GET', '/lead/cohorts', [LeadController::class, 'cohorts'], $g);
        $r->add('POST', '/lead/cohorts', [LeadController::class, 'cohortCreate'], 'staff:program_lead,education_lead,admin');
        $r->add('GET', '/lead/cohorts/{id}', [LeadController::class, 'cohort'], $g);
        $r->add('POST', '/lead/cohorts/{id}/status', [LeadController::class, 'cohortStatus'], 'staff:program_lead,education_lead,admin');
        $r->add('POST', '/lead/cohorts/{id}/enrol', [LeadController::class, 'enrol'], 'staff:program_lead,operations,admin');
        $r->add('GET', '/lead/cohorts/{id}/khan', [LeadController::class, 'khanSetup'], $g);
        $r->add('POST', '/lead/cohorts/{id}/khan/{track}/done', [LeadController::class, 'khanDone'], 'staff:program_lead,admin');
        $r->add('GET', '/lead/cohorts/{id}/khan/import', [LeadController::class, 'khanImportForm'], $g);
        $r->add('POST', '/lead/cohorts/{id}/khan/import', [LeadController::class, 'khanImportUpload'], 'staff:program_lead,admin');
        $r->add('GET', '/lead/khan-imports/{id}', [LeadController::class, 'khanImportShow'], $g);
        $r->add('POST', '/lead/khan-imports/{id}/apply', [LeadController::class, 'khanImportApply'], 'staff:program_lead,admin');
        $r->add('POST', '/lead/khan-imports/{id}/discard', [LeadController::class, 'khanImportDiscard'], 'staff:program_lead,admin');
        $r->add('POST', '/lead/cohorts/{id}/cohort-extension', [LeadController::class, 'cohortExtension'], 'staff:program_lead,education_lead,admin');
        $manage = 'staff:program_lead,education_lead,admin';
        $r->add('GET', '/lead/cohorts/{id}/settings', [ConsoleController::class, 'settings'], $manage);
        $r->add('POST', '/lead/cohorts/{id}/settings', [ConsoleController::class, 'saveSettings'], $manage);
        $r->add('GET', '/lead/cohorts/{id}/board', [ConsoleController::class, 'board'], $g);
        $r->add('GET', '/lead/cohorts/{id}/nudges', [ConsoleController::class, 'nudges'], $manage);
        $r->add('POST', '/lead/cohorts/{id}/nudges', [ConsoleController::class, 'sendNudges'], $manage);
        $r->add('GET', '/lead/enrollments/{id}', [ConsoleController::class, 'learner'], $g);
        foreach (['note', 'message', 'reinvite', 'defer', 'withdraw', 'reinstate'] as $act) {
            $r->add('POST', '/lead/enrollments/{id}/' . $act, [ConsoleController::class, $act], $act === 'reinvite' ? 'staff:program_lead,education_lead,operations,admin' : $manage);
        }
        $r->add('POST', '/lead/payments/import', [ConsoleController::class, 'paymentImport'], 'staff:operations,admin');
        $r->add('POST', '/lead/payments/{id}/edit', [ConsoleController::class, 'paymentEdit'], 'staff:operations,admin');
        // Administration
        $owner = 'staff:education_lead,admin';
        $r->add('GET', '/staff', [AdminController::class, 'home'], $g);
        $r->add('GET', '/staff/users', [AdminController::class, 'users'], 'staff:admin');
        $r->add('POST', '/staff/users/{id}', [AdminController::class, 'saveRoles'], 'staff:admin');
        $r->add('GET', '/staff/curriculum', [AdminController::class, 'curriculum'], $manage);
        $r->add('POST', '/staff/curriculum/{id}/approve', [AdminController::class, 'approveCurriculum'], $owner);
        $r->add('GET', '/staff/certificates/templates', [AdminController::class, 'certificates'], $owner);
        $r->add('POST', '/staff/certificates/templates/{id}/approve', [AdminController::class, 'approveTemplate'], $owner);
        $r->add('POST', '/staff/certificates/assets', [AdminController::class, 'uploadAsset'], $owner);
        $r->add('POST', '/staff/certificates/legacy', [AdminController::class, 'legacyImport'], $owner);
        $r->add('GET', '/staff/settings', [AdminController::class, 'settings'], $manage);
        $r->add('POST', '/staff/settings', [AdminController::class, 'saveSettings'], $manage);
        $r->add('GET', '/staff/audit', [AdminController::class, 'audit'], $owner);
        $r->add('GET', '/staff/analytics', [AdminController::class, 'analytics'], $g);
        $r->add('GET', '/lead/help', [HelpController::class, 'queue'], $g);
        $r->add('GET', '/lead/help/{id}', [HelpController::class, 'staffShow'], $g);
        $r->add('POST', '/lead/help/{id}/reply', [HelpController::class, 'staffReply'], $g);
        $r->add('POST', '/lead/help/{id}/close', [HelpController::class, 'staffClose'], $g);
        $r->add('POST', '/lead/help/{id}/faq', [HelpController::class, 'promote'], 'staff:' . self::CHAT_ROLES);
        $r->add('GET', '/lead/faq', [HelpController::class, 'faqList'], 'staff:' . self::CHAT_ROLES);
        $r->add('GET', '/lead/faq/{slug}', [HelpController::class, 'faqEdit'], 'staff:' . self::CHAT_ROLES);
        $r->add('POST', '/lead/faq/{slug}', [HelpController::class, 'faqSave'], 'staff:' . self::CHAT_ROLES);
        $r->add('GET', '/lead/chat/reports', [ChatController::class, 'reports'], 'staff:' . self::CHAT_ROLES);
        $r->add('POST', '/lead/chat/reports/{id}/resolve', [ChatController::class, 'resolve'], 'staff:' . self::CHAT_ROLES);
        $r->add('POST', '/lead/chat/mute', [ChatController::class, 'mute'], 'staff:' . self::CHAT_ROLES);
        $team = 'staff:' . self::CHAT_ROLES;
        $r->add('GET', '/lead/catchups', [CatchupController::class, 'lead'], $team);
        $r->add('POST', '/lead/catchups', [CatchupController::class, 'create'], $team);
        $r->add('GET', '/lead/catchups/{id}', [CatchupController::class, 'manage'], $team);
        $r->add('POST', '/lead/catchups/{id}/poll', [CatchupController::class, 'poll'], $team);
        $r->add('POST', '/lead/catchups/{id}/schedule', [CatchupController::class, 'schedule'], $team);
        $r->add('POST', '/lead/catchups/{id}/cancel', [CatchupController::class, 'cancel'], $team);
        $r->add('POST', '/lead/catchups/{id}/finish', [CatchupController::class, 'finish'], $team);
        $r->add('POST', '/lead/catchups/questions/{id}/answered', [CatchupController::class, 'markQuestion'], $team);
        $r->add('GET', '/lead/availability', [CatchupController::class, 'availability'], $team);
        $r->add('POST', '/lead/availability', [CatchupController::class, 'addWindow'], 'staff:education_lead,admin');
        $r->add('POST', '/lead/availability/{id}/delete', [CatchupController::class, 'removeWindow'], 'staff:education_lead,admin');
        $r->add('GET', '/lead/extensions', [LeadController::class, 'extensions'], $g);
        $r->add('POST', '/lead/extensions/{id}/decide', [LeadController::class, 'extensionDecide'], 'staff:program_lead,education_lead,admin');
        $r->add('POST', '/lead/enrollments/{id}/grant-extension', [LeadController::class, 'grantExtension'], 'staff:program_lead,education_lead,admin');
        $r->add('GET', '/lead/payments', [LeadController::class, 'payments'], 'staff:operations,education_lead,admin');
        $r->add('POST', '/lead/payments', [LeadController::class, 'paymentRecord'], 'staff:operations,admin');
        $r->add('POST', '/lead/payments/{id}/verify', [LeadController::class, 'paymentVerify'], 'staff:operations,admin');
        $three = 'staff:program_lead,education_lead,admin';
        $approver = 'staff:education_lead,admin';
        $r->add('GET', '/lead/letters', [LeadController::class, 'letters'], $three);
        $r->add('GET', '/lead/letters/{id}', [LetterController::class, 'edit'], $three);
        $r->add('POST', '/lead/letters/{id}/start', [LetterController::class, 'start'], $three);
        $r->add('POST', '/lead/letters/{id}/save', [LetterController::class, 'save'], $three);
        $r->add('POST', '/lead/letters/{id}/regenerate', [LetterController::class, 'regenerate'], $three);
        $r->add('POST', '/lead/letters/{id}/approve', [LetterController::class, 'approve'], $approver);
        $r->add('POST', '/lead/letters/{id}/decline', [LetterController::class, 'decline'], $approver);
        // Graduation, scores, certificates
        $r->add('GET', '/lead/cohorts/{id}/graduation', [CapstoneController::class, 'graduation'], $three);
        $r->add('POST', '/lead/cohorts/{id}/graduation', [CapstoneController::class, 'attendance'], $three);
        $r->add('POST', '/lead/capstones/{id}/review', [CapstoneController::class, 'review'], $three);
        $r->add('GET', '/lead/cohorts/{id}/scores', [ScoreController::class, 'cohort'], $three);
        $r->add('POST', '/lead/cohorts/{id}/scores/compute', [ScoreController::class, 'compute'], $three);
        $r->add('POST', '/lead/cohorts/{id}/scores/quiz', [ScoreController::class, 'quizSave'], $three);
        $r->add('POST', '/lead/cohorts/{id}/scores/quiz-import', [ScoreController::class, 'quizImport'], $three);
        $r->add('GET', '/lead/scores/{id}', [ScoreController::class, 'run'], $three);
        $r->add('GET', '/lead/scores/{id}/csv', [ScoreController::class, 'csv'], $three);
        $r->add('POST', '/lead/scores/{id}/approve', [ScoreController::class, 'approve'], $approver);
        $r->add('POST', '/lead/scores/{id}/publish', [ScoreController::class, 'publish'], $three);
        $r->add('GET', '/lead/certificates', [CertificateController::class, 'index'], $three);
        $r->add('POST', '/lead/certificates/prepare', [CertificateController::class, 'prepare'], $three);
        $r->add('POST', '/lead/certificates/approve', [CertificateController::class, 'approve'], $approver);
        $r->add('POST', '/lead/certificates/render', [CertificateController::class, 'render'], $three);
        $r->add('POST', '/lead/certificates/exception', [CertificateController::class, 'exception'], $approver);
        $r->add('GET', '/lead/certificates/{code}/image', [CertificateController::class, 'image'], $three);
        $r->add('POST', '/lead/certificates/{code}/rename', [CertificateController::class, 'rename'], $three);
        $r->add('POST', '/lead/certificates/{code}/revoke', [CertificateController::class, 'revoke'], $approver);
        return $r;
    }

    public static function handle(Request $req): Response
    {
        Auth::bind($req);
        Flash::load($req);
        try {
            $resp = self::dispatch($req);
        } catch (DomainError $e) {
            $resp = self::domainError($req, $e);
        } catch (\Throwable $e) {
            error_log('lms: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $resp = $req->wantsJson()
                ? Response::json(['ok' => false, 'message' => 'Something went wrong on our side. Please try again.'], 500)
                : Response::html(View::page('error', ['code' => 500, 'message' => 'Something went wrong on our side. Please try again in a minute.'], 'Error'), 500);
        }
        return self::finish($req, $resp);
    }

    private static function dispatch(Request $req): Response
    {
        $m = self::router()->match($req->method, $req->path);
        if ($m === null) {
            return Response::notFound();
        }
        if ($m === false) {
            return new Response(405, 'Method not allowed', ['Allow' => 'GET, POST', 'Content-Type' => 'text/plain']);
        }
        if (self::switchedOff($req->path)) {
            return Response::notFound();
        }
        $guard = $m['guard'];
        if ($guard !== 'public') {
            $user = Auth::user();
            if ($user === null) {
                if ($req->wantsJson() || $req->method !== 'GET') {
                    return Response::json(['ok' => false, 'message' => 'Please sign in again.'], 401);
                }
                return Response::redirect(str_starts_with($req->path, '/lead') ? '/staff/signin' : '/signin');
            }
            if ($guard === 'learner' && !in_array($user['kind'], ['learner'], true)) {
                return Response::redirect('/lead');
            }
            if (str_starts_with($guard, 'staff:') && !Auth::hasAnyRole(explode(',', substr($guard, 6)))) {
                return Response::html(View::page('error', ['code' => 403, 'message' => 'Your role does not include this page.'], 'Not allowed'), 403);
            }
        }
        // /auth/session and the payment intake carry their own proof (a Clerk token, an HMAC signature).
        if ($req->method === 'POST' && !in_array($req->path, ['/auth/session', '/api/intake/payment'], true) && !Auth::checkCsrf($req)) {
            return $req->wantsJson()
                ? Response::json(['ok' => false, 'message' => 'Your session expired. Reload the page and try again.'], 419)
                : Response::html(View::page('error', ['code' => 419, 'message' => 'Your session expired. Go back, reload the page and try again.'], 'Session expired'), 419);
        }
        if ($guard !== 'public' && $req->method === 'GET' && !str_starts_with($req->path, '/api/')) {
            Activity::touch((int) Auth::user()['id']);
        }
        $out = ($m['handler'])($req, $m['params']);
        return $out instanceof Response ? $out : Response::notFound();
    }

    private static function domainError(Request $req, DomainError $e): Response
    {
        if ($req->wantsJson()) {
            return Response::json(['ok' => false, 'reason' => $e->reason, 'message' => $e->getMessage()], 422);
        }
        Flash::add('error', $e->getMessage());
        // Back to the form that was posted: its "return" field, else the page it was sent from (same site only).
        $from = parse_url($req->header('referer'));
        $fallback = '/dashboard';
        if (is_array($from) && ($from['host'] ?? '') === parse_url(Config::baseUrl(), PHP_URL_HOST)) {
            $path = ($from['path'] ?? '/') . (isset($from['query']) ? '?' . $from['query'] : '');
            if (preg_match('#^/(?!/)[A-Za-z0-9/_\-?=&.%]*$#', $path)) {
                $fallback = $path;
            }
        }
        return Response::redirect(self::safeReturn($req, $fallback));
    }

    private static function switchedOff(string $path): bool
    {
        $modules = [
            'assistant' => '#^/api/assistant$#',
            'chat' => '#^/(chat|api/chat|lead/chat)(/|$)#',
            'catchups' => '#^/(catchups|lead/catchups|lead/availability)(/|$)#',
            'ka_import' => '#^/(lead/khan-imports(/|$)|lead/cohorts/\d+/khan/import)#',
            'certificates' => '#^/(certificate|lead/certificates|staff/certificates)(/|$)#',
        ];
        foreach ($modules as $name => $pattern) {
            if (!Config::feature($name) && preg_match($pattern, $path)) {
                return true;
            }
        }
        return false;
    }

    /** Only local paths: never redirect to a URL a form field supplied. */
    public static function safeReturn(Request $req, string $fallback): string
    {
        $to = $req->str('return');
        return ($to !== '' && preg_match('#^/(?!/)[A-Za-z0-9/_\-?=&.%]*$#', $to)) ? $to : $fallback;
    }

    private static function finish(Request $req, Response $resp): Response
    {
        $resp->headers += [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            'Content-Security-Policy' => "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
            'Cache-Control' => 'no-store',
        ];
        if (!Config::isLocal()) {
            $resp->headers['Strict-Transport-Security'] = 'max-age=31536000';
        }
        if (Auth::user() !== null || $req->cookie('lms_flash') !== '' || $resp->status === 303) {
            $resp->cookies[] = Flash::cookieLine();
        }
        return $resp;
    }
}
