<?php

namespace App\Modules\Reporting\Engine;

/**
 * One column of a report. `key` is the alias in the report query. `link` is "kind:rowKey", such
 * as "invoice:invoice_id", which the client turns into a link to the document.
 */
final readonly class Column
{
    private function __construct(
        public string $key,
        public string $label,
        public string $type,
        public bool $total,
        public bool $sortable,
        public ?string $link,
    ) {}

    public static function text(string $key, string $label, ?string $link = null): self
    {
        return new self($key, $label, 'text', false, true, $link);
    }

    public static function date(string $key, string $label): self
    {
        return new self($key, $label, 'date', false, true, null);
    }

    public static function int(string $key, string $label, bool $total = true): self
    {
        return new self($key, $label, 'int', $total, true, null);
    }

    public static function money(string $key, string $label, bool $total = true): self
    {
        return new self($key, $label, 'money', $total, true, null);
    }

    public static function qty(string $key, string $label, bool $total = false): self
    {
        return new self($key, $label, 'qty', $total, true, null);
    }

    public static function percent(string $key, string $label): self
    {
        return new self($key, $label, 'percent', false, true, null);
    }

    public function unsortable(): self
    {
        return new self($this->key, $this->label, $this->type, $this->total, false, $this->link);
    }

    /**
     * @return array{key: string, label: string, type: string, sortable: bool, link: string|null}
     */
    public function toArray(): array
    {
        return ['key' => $this->key, 'label' => $this->label, 'type' => $this->type, 'sortable' => $this->sortable, 'link' => $this->link];
    }
}
