<?php

namespace App\Events\Payment;

use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CoursePurchased
{
    use Dispatchable, SerializesModels;

    public $user;
    public $message;
    public $actionUrl;
    public $actionText;
    public $course;

    /**
     * Create a new event instance.
     *
     * @return void
     */
    public function __construct(User $user, string $message, string $actionUrl, string $actionText = 'مشاهده دوره', $course = null)
    {
        $this->user = $user;
        $this->message = $message;
        $this->actionUrl = $actionUrl;
        $this->actionText = $actionText;
        $this->course = $course;
    }
}
