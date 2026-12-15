<?php

namespace App\Interfaces;

interface LeadRepositoryInterface
{
    public function getAllPaginated(array $filters, int $rowPerPage);

    public function filteredQuery(array $filters);

    public function getById(string $id);

    public function update(string $id, array $data);

    public function delete(string $id);

    /** @return int number of rows updated */
    public function bulkUpdate(array $ids, array $data): int;

    /** @return int number of rows deleted */
    public function bulkDelete(array $ids): int;

    /**
     * Permanently delete every lead (also earlier-deleted ones), so a fresh
     * CSV upload brings them all back. Clients made from leads stay.
     *
     * @return int number of active leads that were deleted
     */
    public function deleteAll(): int;

    public function filterOptions(): array;

    public function getReport(int $days): array;

    public function convertToClient(string $id, array $clientData);

    /**
     * Insert-or-update scraped places (keyed by place_id).
     *
     * @param  array<int, array>  $places  normalized rows (see ApifyService::normalize)
     * @return array{new: int, updated: int}
     */
    public function upsertScraped(array $places, ?string $category, ?string $location): array;
}
