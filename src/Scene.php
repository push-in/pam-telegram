<?php

declare(strict_types=1);

namespace Pam\Telegram;

/**
 * Controls the current step of a wizard scene. The state lives in the chat
 * session, so a scene survives restarts and works under webhooks or PHP-FPM.
 *
 * A step that does not call next(), back(), to() or leave() runs again on the
 * next update, which is how invalid input is re-asked.
 */
final class Scene
{
    private int $target;
    private bool $left = false;

    /** @param array<string, mixed> $data */
    public function __construct(
        public readonly string $name,
        public readonly int $step,
        public array $data,
        private readonly int $steps,
    ) {
        $this->target = $step;
    }

    /** Move to the next step; leaving the scene after the last one. */
    public function next(): void
    {
        $this->target = $this->step + 1;
    }

    public function back(): void
    {
        $this->target = max(0, $this->step - 1);
    }

    public function to(int $step): void
    {
        if ($step < 0 || $step >= $this->steps) {
            throw new \OutOfRangeException("Scene {$this->name} has no step {$step}.");
        }
        $this->target = $step;
    }

    public function leave(): void
    {
        $this->left = true;
    }

    /** @internal Step for the next update, or null when the scene is over. */
    public function nextStep(): ?int
    {
        return $this->left || $this->target >= $this->steps ? null : $this->target;
    }
}
