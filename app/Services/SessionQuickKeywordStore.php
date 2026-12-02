<?php

namespace App\Services;

use App\Contracts\QuickKeywordStore;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Mock quick keyword storage kept in the session, one list per user. Starts empty.
 *
 * @phpstan-import-type QuickKeyword from QuickKeywordStore
 */
class SessionQuickKeywordStore implements QuickKeywordStore
{
    public const string SESSION_KEY = 'mock.quick_keywords';

    public function __construct(protected Session $session) {}

    /**
     * {@inheritDoc}
     */
    public function forUser(User $user): array
    {
        /** @var list<QuickKeyword> $keywords */
        $keywords = array_values((array) $this->session->get($this->keyFor($user), []));

        return $keywords;
    }

    /**
     * {@inheritDoc}
     */
    public function add(User $user, string $text): array
    {
        $keyword = ['id' => (string) Str::uuid(), 'text' => $text];

        $this->session->put($this->keyFor($user), [...$this->forUser($user), $keyword]);

        return $keyword;
    }

    /**
     * {@inheritDoc}
     */
    public function rename(User $user, string $id, string $text): array
    {
        $keywords = $this->forUser($user);
        $renamed = ['id' => $id, 'text' => $text];

        $keywords[$this->indexOrFail($keywords, $id)] = $renamed;

        $this->session->put($this->keyFor($user), $keywords);

        return $renamed;
    }

    /**
     * {@inheritDoc}
     */
    public function remove(User $user, string $id): void
    {
        $keywords = $this->forUser($user);

        unset($keywords[$this->indexOrFail($keywords, $id)]);

        $this->session->put($this->keyFor($user), array_values($keywords));
    }

    /**
     * @param  list<QuickKeyword>  $keywords
     */
    protected function indexOrFail(array $keywords, string $id): int
    {
        foreach ($keywords as $index => $keyword) {
            if ($keyword['id'] === $id) {
                return $index;
            }
        }

        throw new NotFoundHttpException("Quick keyword [{$id}] not found.");
    }

    protected function keyFor(User $user): string
    {
        return self::SESSION_KEY.'.'.$user->getKey();
    }
}
