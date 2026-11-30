<?php
declare(strict_types=1);

namespace Profit360\Modules\Imports;

/** İşleyicinin sonuç ve satır hatalarını bildirdiği bağlam. */
final class ImportContext
{
    public array $stats = ['rows' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
    public array $errors = [];

    public function __construct(public readonly ?int $userId, public readonly ?int $importId, public readonly string $source = 'import', public readonly array $permissions = []) {}

    public function created(): void { $this->stats['rows']++; $this->stats['created']++; }
    public function updated(): void { $this->stats['rows']++; $this->stats['updated']++; }
    public function skipped(): void { $this->stats['rows']++; $this->stats['skipped']++; }
    public function error(int $row, string $field, string $message): void
    {
        $this->stats['rows']++; $this->stats['errors']++;
        if (count($this->errors) < 500) $this->errors[] = ['row' => $row, 'field' => $field, 'message' => $message];
    }
    public function can(string $perm): bool { return in_array($perm, $this->permissions, true); }
}
