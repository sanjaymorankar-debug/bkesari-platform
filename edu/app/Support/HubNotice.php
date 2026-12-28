<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\Response;

/**
 * What the bkesari hub has to know about sign-ins made by a school (D-053),
 * sent in headers on this response; the hub takes them off before the browser
 * sees it (portal/access.js, captureSchoolNotices).
 *
 * The hub keeps its own session for a student. When the school or the student
 * changes the password, whoever signed in with the old one has to go there
 * too, and when a student confirms an email of their own, that email becomes
 * their bkesari ID. App\Models\User reports both, whatever page changed it.
 */
final class HubNotice
{
    /** @var array<string, true> hub user ids whose password changed */
    private array $ended = [];

    private ?string $ownEmail = null;

    public function passwordChanged(string $hubUserId): void
    {
        $this->ended[$hubUserId] = true;
    }

    public function ownEmail(string $email): void
    {
        $this->ownEmail = $email;
    }

    public function writeTo(Response $response): void
    {
        if ($this->ended !== []) {
            $response->headers->set('X-Bkesari-School-End', implode(',', array_keys($this->ended)));
        }

        if ($this->ownEmail !== null) {
            $response->headers->set('X-Bkesari-School-Own', rtrim(strtr(base64_encode($this->ownEmail), '+/', '-_'), '='));
        }
    }
}
