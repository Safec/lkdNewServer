<?php

namespace App\Service;

use App\Entity\Document;
use App\Repository\DocumentRepository;
use League\Flysystem\FilesystemException;
use Symfony\Component\HttpFoundation\File\File;

class DocumentSaveService
{
    public function __construct(
        private readonly DocumentRepository $documentRepository,
        private readonly PrivateUploadService $privateUploadService,
    ) {
    }

    public function save(Document $document): self
    {
        $newFiles = [];
        $files = $document->getFiles();

        foreach ($files as $file) {
            // 1. Разворачиваем массив из формы (UploadFileType)
            if (is_array($file)) {
                $uploadedFile = $file['file'] ?? null;
                $path = $file['path'] ?? null;

                if ($uploadedFile instanceof File) {
                    $file = $uploadedFile;
                } elseif (!empty($path) && is_string($path)) {
                    $file = $path;
                } else {
                    continue;
                }
            }

            // 2. Если это новый загруженный файл
            if ($file instanceof File) {
                try {
                    $newFiles[] = $this->privateUploadService->upload($file, 'documents');
                } catch (FilesystemException) {}
                continue;
            }

            // 3. Если это строка (путь)
            if (is_string($file) && trim($file) !== '') {
                if ($this->privateUploadService->isTemporary($file)) {
                    try {
                        $newFiles[] = $this->privateUploadService->move($file, 'documents');
                    } catch (FilesystemException) {}
                } else {
                    $newFiles[] = $file;
                }
            }
        }

        $document->setFiles($newFiles);
        $this->documentRepository->save($document);

        return $this;
    }

    public function flush(): self
    {
        $this->documentRepository->flush();

        return $this;
    }
}