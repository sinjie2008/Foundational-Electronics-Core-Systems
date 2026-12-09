<?php
declare(strict_types=1);

namespace CatalogSuite\Services;

use CatalogSuite\Http\CatalogApiException;
use CatalogSuite\Http\MediaAccess;
use CatalogSuite\Repositories\MediaRepository;
use CatalogSuite\Support\MediaRuntime;
use CatalogSuite\Support\MediaStorageRegistry;
use mysqli;

/** Editable content for the virtual Products root and supported category hero slots. */
final class ProductsLandingContentService
{
    private const LANDING_FIELDS = [
        'products_landing_introduction',
        'products_landing_hero_image_alt',
    ];

    public function __construct(private mysqli $db)
    {
    }

    /** @return array{content: array<string, mixed>, media: array<string, string>} */
    public function landing(): array
    {
        $manager = $this->landingForManager();
        unset($manager['content']['products_landing_hero_image_media_id']);
        unset($manager['content']['products_landing_hero_mobile_image_media_id']);
        return $manager;
    }

    /** @return array{content: array<string, mixed>, media: array<string, string>} */
    public function landingForManager(): array
    {
        $stored = $this->readContent('products_landing_content', null);
        $content = array_intersect_key($stored, array_flip([...self::LANDING_FIELDS, 'products_landing_hero_image_media_id', 'products_landing_hero_mobile_image_media_id']));
        $content += [
            'products_landing_introduction' => 'Comprehensive range of general and automotive electronic components, including EMC, magnetic, transformer, and wireless power solutions, engineered for high efficiency and reliable performance.',
            'products_landing_hero_image_media_id' => null,
            'products_landing_hero_mobile_image_media_id' => null,
            'products_landing_hero_image_alt' => 'Superworld Product Portfolio',
        ];
        $media = (new PublicCatalogMediaResolver($this->db))->legacyUrls([
            'products_landing_hero_image_media_id' => $content['products_landing_hero_image_media_id'],
            'products_landing_hero_mobile_image_media_id' => $content['products_landing_hero_mobile_image_media_id'],
        ], true);
        return ['content' => $content, 'media' => $media];
    }

    /** @param array<string, mixed> $payload */
    public function saveLanding(array $payload): array
    {
        $content = $payload['content'] ?? [];
        $selections = $payload['mediaSelections'] ?? [];
        if (!is_array($content) || !is_array($selections)) {
            throw new CatalogApiException('VALIDATION_ERROR', 'Content and media selections must be objects.', 422);
        }
        $this->rejectUnknownKeys($content, self::LANDING_FIELDS);
        $this->rejectUnknownKeys($selections, ['products_landing_hero_image_media_id', 'products_landing_hero_mobile_image_media_id']);
        foreach (self::LANDING_FIELDS as $key) {
            if (array_key_exists($key, $content)) {
                $this->validateText($key, $content[$key]);
            }
        }
        $this->saveContent('products_landing_content', null, $content, $selections, self::LANDING_FIELDS, ['products_landing_hero_image_media_id', 'products_landing_hero_mobile_image_media_id']);
        return $this->landingForManager();
    }

    /** @return array{categoryId:int,heroImageField:array{key:string,label:string,guidance:string},content:array<string,mixed>,media:array<string,string>} */
    public function categoryHero(int $categoryId): array
    {
        $this->requireSupportedCategory($categoryId);
        $content = $this->readContent('category_content', $categoryId);
        $media = (new PublicCatalogMediaResolver($this->db))->legacyUrls([
            'category_hero_image_media_id' => $content['category_hero_image_media_id'] ?? null,
            'category_hero_mobile_image_media_id' => $content['category_hero_mobile_image_media_id'] ?? null,
        ], true);
        return [
            'categoryId' => $categoryId,
            'heroImageField' => [
                'key' => 'category_hero_image_media_id',
                'label' => 'Category Hero Image 1320 x 396',
                'guidance' => 'Select a 1320 x 396 image from the Media Library.',
            ],
            'content' => array_intersect_key($content, array_flip(['category_hero_image_media_id', 'category_hero_mobile_image_media_id', 'category_hero_image_alt'])),
            'media' => $media,
        ];
    }

    /** @param array<string, mixed> $payload */
    public function saveCategoryHero(array $payload): array
    {
        $categoryId = filter_var($payload['categoryId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($categoryId === false) {
            throw new CatalogApiException('VALIDATION_ERROR', 'A valid categoryId is required.', 422);
        }
        $this->requireSupportedCategory((int) $categoryId);
        $content = $payload['content'] ?? [];
        $selections = $payload['mediaSelections'] ?? [];
        if (!is_array($content) || !is_array($selections)) {
            throw new CatalogApiException('VALIDATION_ERROR', 'Content and media selections must be objects.', 422);
        }
        $this->rejectUnknownKeys($content, ['category_hero_image_alt']);
        $this->rejectUnknownKeys($selections, ['category_hero_image_media_id', 'category_hero_mobile_image_media_id']);
        if (array_key_exists('category_hero_image_alt', $content)) {
            $this->validateText('category_hero_image_alt', $content['category_hero_image_alt']);
        }
        $this->saveContent('category_content', (int) $categoryId, $content, $selections, ['category_hero_image_alt'], ['category_hero_image_media_id', 'category_hero_mobile_image_media_id']);
        return $this->categoryHero((int) $categoryId);
    }

    /** @param array<string, mixed> $content @param array<string, mixed> $selections @param list<string> $textFields */
    private function saveContent(string $table, ?int $ownerId, array $content, array $selections, array $textFields, array $imageKeys): void
    {
        foreach ($imageKeys as $imageKey) {
            $mediaSelection = $selections[$imageKey] ?? null;
            $hasMedia = array_key_exists($imageKey, $selections);
            if ($hasMedia && $mediaSelection !== null && (!is_array($mediaSelection)
                || (!array_key_exists('mediaId', $mediaSelection) || $mediaSelection['mediaId'] !== null && !is_string($mediaSelection['mediaId'])))) {
                throw new CatalogApiException('VALIDATION_ERROR', 'Media selection must provide a mediaId or null.', 422);
            }
        }
        $this->db->begin_transaction();
        try {
            if ($table === 'products_landing_content') {
                $this->db->query("SELECT field_key FROM products_landing_content WHERE field_key='products_landing_introduction' FOR UPDATE")->free();
            } else {
                $lock = $this->db->prepare('SELECT id FROM category WHERE id=? FOR UPDATE');
                $lock->bind_param('i', $ownerId);
                $lock->execute();
                $lockResult = $lock->get_result();
                $lockedCategory = $lockResult->fetch_assoc();
                if ($lockedCategory === null) {
                    throw new CatalogApiException('CATEGORY_NOT_FOUND', 'Category not found.', 404);
                }
                $lockResult->free();
                $lock->close();
                $this->requireSupportedCategory((int) $ownerId);
            }
            foreach ($imageKeys as $imageKey) {
                $mediaSelection = $selections[$imageKey] ?? null;
                if (!array_key_exists($imageKey, $selections)) {
                    continue;
                }
                $existing = $this->storedValue($table, $ownerId, $imageKey);
                if ($mediaSelection === null || $mediaSelection['mediaId'] === null) {
                    if ($existing !== null && $existing !== '') {
                        MediaAccess::requirePermission('replace');
                    }
                    $this->writeValue($table, $ownerId, $imageKey, null);
                } else {
                    $mediaId = trim((string) $mediaSelection['mediaId']);
                    if (!preg_match('/^[a-f0-9-]{36}$/i', $mediaId)) {
                        throw new CatalogApiException('MEDIA_ID_INVALID', 'Choose a valid Media Library asset.', 422);
                    }
                    MediaAccess::requirePermission('attach');
                    if ($existing !== null && $existing !== '' && $existing !== $mediaId) {
                        MediaAccess::requirePermission('replace');
                    }
                    $repository = MediaRuntime::repository($this->db);
                    $lockedAsset = $repository->asset($mediaId, true);
                    if ($lockedAsset['visibility'] !== 'public_catalog') {
                        throw new CatalogApiException('MEDIA_NOT_PUBLIC', 'Choose an image available to the public Catalog.', 422);
                    }
                    $asset = (new \CatalogSuite\Services\MediaAssignmentService($repository, new MediaStorageRegistry()))
                        ->selection($mediaId, true, $lockedAsset);
                    $this->writeValue($table, $ownerId, $imageKey, (string) $asset['id']);
                }
            }
            foreach ($textFields as $key) {
                if (array_key_exists($key, $content)) {
                    $this->writeValue($table, $ownerId, $key, $content[$key] === '' ? null : $content[$key]);
                }
            }
            MediaRuntime::sync($this->db, $table === 'products_landing_content' ? 'products_landing_content' : 'category_content', $ownerId ?? 1);
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
    }

    private function validateText(string $key, mixed $value): void
    {
        if (!is_string($value) || strlen($value) > 65535) {
            throw new CatalogApiException('VALIDATION_ERROR', 'Content must be text no longer than 65,535 UTF-8 bytes.', 422, [$key => 'Invalid text value.']);
        }
    }

    /** @param array<string, mixed> $values @param list<string> $allowed */
    private function rejectUnknownKeys(array $values, array $allowed): void
    {
        $unknown = array_diff(array_keys($values), $allowed);
        if ($unknown !== []) {
            throw new CatalogApiException('VALIDATION_ERROR', 'The request contains unsupported content fields.', 422, ['fields' => array_values($unknown)]);
        }
    }

    /** @return array<string, mixed> */
    private function readContent(string $table, ?int $ownerId): array
    {
        $tableCheck = $this->db->query("SHOW TABLES LIKE '" . $table . "'");
        $installed = $tableCheck->num_rows > 0;
        $tableCheck->free();
        if (!$installed) {
            return [];
        }
        if ($table === 'products_landing_content') {
            $stmt = $this->db->prepare('SELECT field_key,value FROM products_landing_content');
        } else {
            $stmt = $this->db->prepare('SELECT field_key,value FROM category_content WHERE category_id=?');
            $stmt->bind_param('i', $ownerId);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        $content = [];
        while ($row = $result->fetch_assoc()) {
            $content[(string) $row['field_key']] = $row['value'];
        }
        $stmt->close();
        return $content;
    }

    private function storedValue(string $table, ?int $ownerId, string $key): ?string
    {
        if ($table === 'products_landing_content') {
            $stmt = $this->db->prepare('SELECT value FROM products_landing_content WHERE field_key=?');
            $stmt->bind_param('s', $key);
        } else {
            $stmt = $this->db->prepare('SELECT value FROM category_content WHERE category_id=? AND field_key=?');
            $stmt->bind_param('is', $ownerId, $key);
        }
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $result === null ? null : (string) ($result['value'] ?? '');
    }

    private function writeValue(string $table, ?int $ownerId, string $key, ?string $value): void
    {
        if ($table === 'category_content' && $value === null) {
            $stmt = $this->db->prepare('DELETE FROM category_content WHERE category_id=? AND field_key=?');
            $stmt->bind_param('is', $ownerId, $key);
            $stmt->execute();
            $stmt->close();
            return;
        }
        if ($table === 'products_landing_content') {
            $stmt = $this->db->prepare('INSERT INTO products_landing_content (field_key,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)');
            $stmt->bind_param('ss', $key, $value);
        } else {
            $stmt = $this->db->prepare('INSERT INTO category_content (category_id,field_key,value) VALUES (?,?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)');
            $stmt->bind_param('iss', $ownerId, $key, $value);
        }
        $stmt->execute();
        $stmt->close();
    }

    private function requireSupportedCategory(int $categoryId): void
    {
        $category = (new MediaRepository($this->db))->one('SELECT id,parent_id,name,type FROM category WHERE id=?', [$categoryId]);
        if ($category === null || $category['type'] !== 'category') {
            throw new CatalogApiException('CATEGORY_NOT_FOUND', 'Category not found.', 404);
        }
        $isRoot = $category['parent_id'] === null && in_array($category['name'], ['General Products', 'Automotive Products'], true);
        $parent = $category['parent_id'] === null ? null : (new MediaRepository($this->db))->one('SELECT id,parent_id,name,type FROM category WHERE id=?', [(int) $category['parent_id']]);
        $isImmediateChild = $parent !== null && $parent['type'] === 'category' && $parent['parent_id'] === null
            && in_array($parent['name'], ['General Products', 'Automotive Products'], true);
        if (!$isRoot && !$isImmediateChild) {
            throw new CatalogApiException('CATEGORY_NOT_SUPPORTED', 'Hero editing is limited to General Products, Automotive Products, and their immediate categories.', 422);
        }
    }
}
