<?php

declare(strict_types=1);

namespace BNT\Controllers;

/**
 * The CSRF check the admin form handlers share: a stale or missing token sends the admin back to the page they came
 * from with the usual "expired" message. The using controller has a $session property.
 */
trait GuardsCsrf
{
    private function csrf(string $back): void
    {
        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header("Location: $back");
            exit;
        }
    }
}
