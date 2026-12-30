<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Repository\DocumentRepository;
use App\Repository\UserRepository;
use Psr\Log\LoggerInterface;

/**
 * Синхронизирует дизайнера (User) с Битрикс24:
 *  - находит/создаёт карточку дизайнера по телефону;
 *  - сохраняет bitrixDesignerId в User;
 *  - собирает все документы пользователя в ZIP и пишет в поле «Архив документов»;
 *  - выставляет стадию: PREPARATION (есть документы) / NEW (нет документов, только создан).
 *
 * Никогда не бросает исключения — только логирует.
 */
class DesignerBitrixSyncService
{
    private const STAGE_NEW = 'DT1042_14:NEW';
    private const STAGE_PREPARATION = 'DT1042_14:PREPARATION';

    public function __construct(
        private readonly Bitrix24DesignerService $bitrix24,
        private readonly DocumentRepository $documentRepository,
        private readonly UserRepository $userRepository,
        private readonly LoggerInterface $logger,
        private readonly string $assignedById,
    ) {
    }

    public function sync(User $user): void
    {
        try {
            $this->doSync($user);
        } catch (\Throwable $e) {
            $this->logger->error('DesignerBitrixSync: необработанная ошибка.', [
                'user_id' => $user->getId(),
                'error'   => $e->getMessage(),
                'trace'   => $e->getTraceAsString(),
            ]);
        }
    }

    private function doSync(User $user): void
    {
        $profile = $user->getProfile();
        $phone = $profile->getPhone();

        if ($phone === null || $phone === '') {
            return;
        }

        $phone = PhoneParser::normalize((string)$phone);

        if (!PhoneParser::isValid($phone)) {
            $this->logger->warning('DesignerBitrixSync: невалидный телефон.', [
                'user_id' => $user->getId(),
                'phone'   => $phone,
            ]);
            return;
        }

        // 1. Найти/создать дизайнера
        $bitrixId = $user->getBitrixDesignerId();

        if ($bitrixId === null) {
            $bitrixId = $this->bitrix24->findDesignerByPhone($phone);

            if ($bitrixId !== null) {
                $user->setBitrixDesignerId($bitrixId);
                $this->userRepository->flush();
            }
        }

        $created = false;

        if ($bitrixId === null) {
            $designerData = [
                'fullName'     => $profile->getFullName(),
                'phone'        => $phone,
                'email'        => $user->getEmail(),
                'telegram'     => $profile->getTelegram(),
                'city'         => $profile->getCity(),
                'assignedById' => (int)$this->assignedById,
                'sourceId'     => 'WEB',
                'opened'       => 'Y',
                'sourceCustom' => 'Форма регистрации lkd.askona.ru',
            ];

            $bitrixId = $this->bitrix24->createDesignerItem($designerData);

            if ($bitrixId === null) {
                $this->logger->error('DesignerBitrixSync: не удалось создать дизайнера.', [
                    'user_id' => $user->getId(),
                    'phone'   => $phone,
                ]);
                return;
            }

            $created = true;
            $user->setBitrixDesignerId($bitrixId);
            $this->userRepository->flush();
        }

        // 2. Документы — через репозиторий
        $documents = $this->documentRepository->findBy(['relatedUser' => $user]);

        $files = [];
        foreach ($documents as $document) {
            foreach ($document->getFiles() as $file) {
                $files[] = $file;
            }
        }

// 3. Архив + стадия
        if ($files !== []) {
            $archiveOk = $this->bitrix24->syncDesignerArchive($bitrixId, $files);

            if ($archiveOk) {
                $currentStage = $this->bitrix24->getDesignerStage($bitrixId);

                // PREPARATION ставим только если текущая стадия NEW (или пустая)
                if ($currentStage === self::STAGE_NEW) {
                    $this->bitrix24->setDesignerStage($bitrixId, self::STAGE_PREPARATION);
                }

                $this->bitrix24->addDesignerTimelineComment($bitrixId, $files, 'Документы дизайнера');

            } else {
                $this->logger->warning('DesignerBitrixSync: архив не загружен, стадия не изменена.', [
                    'user_id'   => $user->getId(),
                    'bitrix_id' => $bitrixId,
                ]);
            }
        } elseif ($created) {
            $this->bitrix24->setDesignerStage($bitrixId, self::STAGE_NEW);
        }
    }
}