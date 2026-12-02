<?php

namespace App\Models;

use App\Concerns\ReadsCentralIdentity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An employee record in the central identity database (read only).
 *
 * @property int $id
 * @property int $user_id
 * @property string $employee_code
 * @property string|null $title
 * @property string $first_name
 * @property string $last_name
 * @property string|null $nickname
 * @property string|null $mobile
 * @property string|null $department
 * @property string|null $division
 * @property string|null $position
 * @property string|null $branch
 */
class Employee extends Model
{
    use ReadsCentralIdentity;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * First and last name, e.g. "สมชาย รักบริการ".
     */
    public function fullName(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }
}
