<?php

declare(strict_types=1);

namespace App\Service;

use Bitrix24\SDK\Core\Exceptions\BaseException;
use Bitrix24\SDK\Services\ServiceBuilder;
use Bitrix24\SDK\Services\ServiceBuilderFactory;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Psr\Log\NullLogger;

/**
 * Сервис для работы со смарт-процессами Битрикс24:
 *  - «Дизайнеры» (entityTypeId: 1042)
 *  - «Уведомление» (entityTypeId: 1044)
 */
class Bitrix24DesignerService
{
    private const DESIGNER_ARCHIVE_FIELD = 'UF_CRM_8_1791537547965';

    private ServiceBuilder $serviceBuilder;

    public function __construct(
        private string $webhookUrl,
        private int $designerEntityTypeId,
        private int $notificationEntityTypeId,
        private LoggerInterface $logger,
        private FilesystemOperator $privateStorage,
    ) {
        $this->serviceBuilder = (new ServiceBuilderFactory(new EventDispatcher(), new NullLogger()))
            ->initFromWebhook($webhookUrl);
    }

    public function findNotificationByTitle(string $title): ?int
    {
        try {
            $result = $this->serviceBuilder
                ->getCRMScope()
                ->item()
                ->list(
                    $this->notificationEntityTypeId,
                    [],
                    ['title' => $title],
                    ['id']
                );

            $items = $result->getItems();
            return $items !== [] ? (int)$items[0]->id : null;
        } catch (BaseException $e) {
            $this->logger->error('Bitrix24: ошибка поиска уведомления.', [
                'message' => $e->getMessage(),
                'title'   => $title,
            ]);
            return null;
        }
    }

    /**
     * Возвращает всех дизайнеров (постранично).
     *
     * @return array<int, object>
     */
    public function listAllDesigners(array $select = ['id']): array
    {
        $all = [];
        $start = 0;

        do {
            $result = $this->serviceBuilder
                ->getCRMScope()
                ->item()
                ->list(
                    $this->designerEntityTypeId,
                    ['id' => 'ASC'],
                    [],
                    $select,
                    $start
                );

            $items = $result->getItems();
            foreach ($items as $item) {
                $all[] = $item;
            }

            $start += 50;
        } while (count($items) === 50);

        return $all;
    }

    /**
     * Возвращает текущую стадию дизайнера (stageId).
     */
    public function getDesignerStage(int $bitrixId): ?string
    {
        try {
            $result = $this->serviceBuilder
                ->getCRMScope()
                ->item()
                ->get($this->designerEntityTypeId, $bitrixId, ['stageId']);

            return $result->item()->stageId ?? null;
        } catch (BaseException $e) {
            $this->logger->error('Bitrix24: ошибка получения стадии дизайнера.', [
                'item_id' => $bitrixId,
                'message' => $e->getMessage(),
            ]);
            return null;
        }
    }

    public function addNotificationTimelineComment(int $notificationBitrixId, array $filePaths, string $comment = 'Файлы уведомления'): bool
    {
        try {
            $files = [];
            foreach ($filePaths as $path) {
                if ($this->privateStorage->has($path)) {
                    $files[] = [
                        basename($path),
                        base64_encode($this->privateStorage->read($path)),
                    ];
                }
            }

            if ($files === []) {
                return false;
            }

            $this->serviceBuilder
                ->getCRMScope()
                ->core
                ->call('crm.timeline.comment.add', [
                    'fields' => [
                        'ENTITY_ID'   => $notificationBitrixId,
                        'ENTITY_TYPE' => 'DYNAMIC_1044',
                        'COMMENT'     => $comment,
                        'FILES'       => $files,
                    ],
                ]);

            return true;
        } catch (BaseException $e) {
            $this->logger->error('Bitrix24: ошибка добавления комментария в таймлайн уведомления.', [
                'notification_id' => $notificationBitrixId,
                'message'         => $e->getMessage(),
            ]);
            return false;
        }
    }

    public function addDesignerTimelineComment(int $designerBitrixId, array $filePaths, string $comment = 'Документы дизайнера'): bool
    {
        try {
            $files = [];
            foreach ($filePaths as $path) {
                if ($this->privateStorage->has($path)) {
                    $files[] = [
                        basename($path),
                        base64_encode($this->privateStorage->read($path)),
                    ];
                }
            }

            if ($files === []) {
                return false;
            }

            $this->serviceBuilder
                ->getCRMScope()
                ->core
                ->call('crm.timeline.comment.add', [
                    'fields' => [
                        'ENTITY_ID'   => $designerBitrixId,
                        'ENTITY_TYPE' => 'DYNAMIC_1042',
                        'COMMENT'     => $comment,
                        'FILES'       => $files,
                    ],
                ]);

            return true;
        } catch (BaseException $e) {
            $this->logger->error('Bitrix24: ошибка добавления комментария в таймлайн.', [
                'designer_id' => $designerBitrixId,
                'message'     => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Создаёт элемент в смарт-процессе «Дизайнеры».
     */
    public function createDesignerItem(array $designerData): ?int
    {
        try {
            $fields = [
                'title'        => $this->buildTitle($designerData),
                'assignedById' => $designerData['assignedById'] ?? null,
                'sourceId'     => $designerData['sourceId'] ?? null,
                'contactIds'   => $designerData['contactIds'] ?? null,
                'companyId'    => $designerData['companyId'] ?? null,
                'opened'       => $designerData['opened'] ?? 'Y',
            ];

            $fullName = $designerData['fullName'] ?? $this->buildTitle($designerData);
            $this->assignIfNotEmpty($fields, 'ufCrm8_1785681584', $fullName);
            $this->assignIfNotEmpty($fields, 'ufCrm8_1785681594', $designerData['nrec'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm8_1785681605', $designerData['firstContactDate'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm8_1785681675', $designerData['phone'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm8_1785681681', $designerData['email'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm8_1785681689', $designerData['telegram'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm8_1785681701', $designerData['whatsapp'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm8_1785681727', $designerData['agentStatus'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm8_1786093641033', $designerData['additionalContacts'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm8_1791537654775', $designerData['sourceCustom'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm8_1786523515', $designerData['edo'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm8_1786523572552', $designerData['city'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm8_1791187413813', true);
            $this->assignIfNotEmpty($fields, 'parentId1044', $designerData['parentId1044'] ?? null);

            $fields = array_filter($fields, static fn($v) => $v !== null);

            $result = $this->serviceBuilder
                ->getCRMScope()
                ->item()
                ->add($this->designerEntityTypeId, $fields);

            $itemId = (int)$result->item()->id;

            $this->logger->info('Bitrix24: создан элемент «Дизайнеры».', [
                'item_id'        => $itemId,
                'entity_type_id' => $this->designerEntityTypeId,
            ]);

            return $itemId;

        } catch (BaseException $e) {
            $this->logger->error('Bitrix24: ошибка создания «Дизайнеры».', [
                'message' => $e->getMessage(),
                'code'    => $e->getCode(),
                'data'    => $designerData,
            ]);

            return null;
        }
    }

    /**
     * Обновляет элемент «Дизайнеры» (только переданные поля).
     */
    public function updateDesignerItem(int $bitrixId, array $fields): bool
    {
        try {
            $fields = array_filter($fields, static fn($v) => $v !== null && $v !== '');

            if ($fields === []) {
                return true;
            }

            $this->serviceBuilder
                ->getCRMScope()
                ->item()
                ->update($this->designerEntityTypeId, $bitrixId, $fields);

            $this->logger->info('Bitrix24: обновлён элемент «Дизайнеры».', [
                'item_id'        => $bitrixId,
                'entity_type_id' => $this->designerEntityTypeId,
            ]);

            return true;
        } catch (BaseException $e) {
            $this->logger->error('Bitrix24: ошибка обновления «Дизайнеры».', [
                'message' => $e->getMessage(),
                'code'    => $e->getCode(),
                'item_id' => $bitrixId,
                'fields'  => $fields,
            ]);

            return false;
        }
    }

    public function setDesignerStage(int $bitrixId, string $stageId): bool
    {
        return $this->updateDesignerItem($bitrixId, ['stageId' => $stageId]);
    }

    public function findOrCreateDesignerByPhone(string $phone, array $designerData): ?int
    {
        $existingId = $this->findDesignerByPhone($phone);

        if ($existingId !== null) {
            return $existingId;
        }

        return $this->createDesignerItem($designerData);
    }

    /**
     * Собирает ZIP из всех документов пользователя и пишет в поле «Архив документов».
     *
     * @param string[] $filePaths Относительные пути внутри private.storage.
     */
    public function syncDesignerArchive(int $bitrixId, array $filePaths): bool
    {
        $zipContent = $this->buildArchiveZipContent($filePaths);

        if ($zipContent === null) {
            $this->logger->warning('Bitrix24: не удалось собрать архив документов.', [
                'item_id' => $bitrixId,
                'files'   => $filePaths,
            ]);

            return false;
        }

        return $this->updateDesignerItem($bitrixId, [
            self::DESIGNER_ARCHIVE_FIELD => ['archive.zip', base64_encode($zipContent)],
        ]);
    }

    /**
     * Создаёт элемент в смарт-процессе «Уведомление».
     */
    public function createNotificationItem(array $notificationData): ?int
    {
        try {
            $fields = [
                'title'        => $notificationData['title'] ?? 'Новое уведомление',
                'assignedById' => $notificationData['assignedById'] ?? null,
                'contactIds'   => $notificationData['contactIds'] ?? null,
                'companyId'    => $notificationData['companyId'] ?? null,
                'opened'       => $notificationData['opened'] ?? 'Y',
            ];

            $this->assignIfNotEmpty($fields, 'ufCrm10_1785741627984', $notificationData['designerPhone'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm10_1785741642648', $notificationData['clientPhone'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm10_1785741651080', $notificationData['deliveryAddress'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm10_1785741661079', $notificationData['clientFullName'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm10_1785741723360', $notificationData['project'] ?? null);
            $this->assignIfNotEmpty($fields, 'ufCrm10_1798196102741', $notificationData['createdAt'] ?? null);

            $this->assignIfNotEmpty($fields, 'parentId1042', $notificationData['parentId1042'] ?? null);
            if (!empty($notificationData['projectFiles'])) {
                $fields['ufCrm10_1785741729607'] = $notificationData['projectFiles'];
            }

            $fields = array_filter($fields, static fn($v) => $v !== null);

            $this->logger->debug('Notification fields', $fields);

            $result = $this->serviceBuilder
                ->getCRMScope()
                ->item()
                ->add($this->notificationEntityTypeId, $fields);

            $itemId = (int)$result->item()->id;

            $this->logger->info('Bitrix24: создан элемент «Уведомление».', [
                'item_id'        => $itemId,
                'entity_type_id' => $this->notificationEntityTypeId,
            ]);

            return $itemId;

        } catch (BaseException $e) {
            $this->logger->error('Bitrix24: ошибка создания «Уведомление».', [
                'message' => $e->getMessage(),
                'code'    => $e->getCode(),
                'data'    => $notificationData,
            ]);

            return null;
        }
    }

    /**
     * Создаёт уведомление с файлами из private.storage (относительные пути).
     *
     * @param string[] $relativePaths Относительные пути внутри private.storage.
     */
    public function createNotificationItemWithFilesFromStorage(array $notificationData, array $relativePaths = []): ?int
    {
        if ($relativePaths === []) {
            return $this->createNotificationItem($notificationData);
        }

        $path = $relativePaths[0];

        if (!$this->privateStorage->has($path)) {
            $this->logger->warning('Bitrix24: файл не найден в storage.', ['path' => $path]);
            return $this->createNotificationItem($notificationData);
        }

        $content = $this->privateStorage->read($path);

        if ($content === '') {
            $this->logger->warning('Bitrix24: не удалось прочитать файл из storage.', ['path' => $path]);
            return $this->createNotificationItem($notificationData);
        }

        $notificationData['projectFiles'] = [
            basename($path),
            base64_encode($content),
        ];

        $this->logger->info('Bitrix24: файл подготовлен к отправке.', [
            'name'       => basename($path),
            'size'       => strlen($content),
        ]);

        return $this->createNotificationItem($notificationData);
    }

    /**
     * Создаёт дизайнера и сразу связанное уведомление.
     *
     * @return array{designerId: ?int, notificationId: ?int}
     */
    public function createDesignerWithNotification(array $designerData, ?array $notificationData = null): array
    {
        $designerId = $this->createDesignerItem($designerData);

        if ($designerId === null) {
            return ['designerId' => null, 'notificationId' => null];
        }

        $notificationData ??= [];
        $notificationData['parentId1042'] ??= $designerId;
        $notificationData['title'] ??= 'Новый дизайнер: ' . $this->buildTitle($designerData);
        $notificationData['assignedById'] ??= $designerData['assignedById'] ?? null;
        $notificationData['designerPhone'] ??= $designerData['phone'] ?? null;

        $notificationId = $this->createNotificationItem($notificationData);

        return [
            'designerId'     => $designerId,
            'notificationId' => $notificationId,
        ];
    }

    public function findDesignerByPhone(string $phone): ?int
    {
        try {
            $result = $this->serviceBuilder
                ->getCRMScope()
                ->item()
                ->list(
                    $this->designerEntityTypeId,
                    [],
                    ['ufCrm8_1785681675' => $phone],
                    ['id']
                );

            $items = $result->getItems();

            return $items !== [] ? (int)$items[0]->id : null;

        } catch (BaseException $e) {
            $this->logger->error('Bitrix24: ошибка поиска дизайнера по телефону.', [
                'message' => $e->getMessage(),
                'phone'   => $phone,
            ]);

            return null;
        }
    }

    private function buildTitle(array $data): string
    {
        if (!empty($data['fullName'])) {
            return trim($data['fullName']);
        }

        $parts = array_filter([
            $data['lastName']   ?? null,
            $data['name']       ?? null,
            $data['middleName'] ?? null,
        ]);

        $title = trim(implode(' ', $parts));

        return $title !== '' ? $title : 'Новый дизайнер';
    }

    private function assignIfNotEmpty(array &$fields, string $code, mixed $value): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $fields[$code] = $value;
    }

    /**
     * Собирает ZIP в память и возвращает его содержимое.
     *
     * @param string[] $filePaths Относительные пути внутри private.storage.
     */
    private function buildArchiveZipContent(array $filePaths): ?string
    {
        $existing = [];

        foreach ($filePaths as $path) {
            try {
                if ($this->privateStorage->has($path)) {
                    $existing[$path] = $this->privateStorage->read($path);
                } else {
                    $this->logger->warning('Bitrix24: файл не найден в storage, пропуск.', ['path' => $path]);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Bitrix24: не удалось прочитать файл для архива.', [
                    'path'  => $path,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($existing === []) {
            return null;
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'bitrix_archive_') . '.zip';
        $zip = new \ZipArchive();

        if ($zip->open($tmpFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpFile);
            return null;
        }

        foreach ($existing as $path => $content) {
            $zip->addFromString(basename($path), $content);
        }

        $zip->close();

        $content = file_get_contents($tmpFile);
        @unlink($tmpFile);

        return $content === false ? null : $content;
    }

    public function debugItemGet(int $entityTypeId, int $itemId, array $select = []): array
    {
        $result = $this->serviceBuilder
            ->getCRMScope()
            ->item()
            ->get($entityTypeId, $itemId, $select);

        return [
            'class' => get_class($result),
            'item'  => $result->item(),
        ];
    }

    public function debugCoreCall(string $method, array $params = []): array
    {
        $result = $this->serviceBuilder
            ->getCRMScope()
            ->core
            ->call($method, $params);

        return [
            'class'   => get_class($result),
            'result'  => $result->getResponseData()->getResult(),
            'errors'  => $result->getResponseData()->getErrors(),
        ];
    }
}