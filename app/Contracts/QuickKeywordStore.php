<?php

namespace App\Contracts;

use App\Models\User;

/**
 * Each booker's saved "quick keywords": reusable mission or place text for the new request form.
 *
 * The application currently binds a session-backed implementation, so keywords last
 * as long as the signed-in session. Swap the binding in AppServiceProvider for a
 * database-backed implementation to keep them across sessions and devices.
 *
 * @phpstan-type QuickKeyword array{id: string, text: string}
 */
interface QuickKeywordStore
{
    /**
     * Get the user's keywords in the order they were added.
     *
     * @return list<QuickKeyword>
     */
    public function forUser(User $user): array;

    /**
     * Add a keyword for the user.
     *
     * @return QuickKeyword
     */
    public function add(User $user, string $text): array;

    /**
     * Change the text of one of the user's keywords.
     *
     * @return QuickKeyword
     */
    public function rename(User $user, string $id, string $text): array;

    /**
     * Remove one of the user's keywords.
     */
    public function remove(User $user, string $id): void;
}
