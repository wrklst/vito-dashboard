<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Attention;

/**
 * How many of something are as they should be. What is not known is not counted as good.
 */
final readonly class Stat
{
    /**
     * @param  string  $what  Such as "up to date".
     * @param  string  $note  What the numbers leave out.
     * @param  ?string  $label  Said instead of the numbers.
     * @param  bool  $complete  Whether everything could be counted. "All" is only said when it was.
     */
    public function __construct(public int $good, public int $total, public string $what = '', public string $note = '', public bool $complete = true, public ?string $label = null) {}

    public function ok(): bool
    {
        return $this->complete && $this->good === $this->total;
    }

    public function text(): string
    {
        return $this->label ?? ($this->ok() ? ($this->total === 1 ? '1' : "All {$this->total}") : "{$this->good} of {$this->total}")." {$this->what}";
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['text' => $this->text(), 'what' => $this->what, 'good' => $this->good, 'total' => $this->total, 'ok' => $this->ok(), 'note' => $this->note];
    }
}
