<?php

/** @noinspection PhpUnused */

namespace App\Entity;

use App\Repository\DocumentRepository;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: DocumentRepository::class)]
class Document
{
    public const NAME_DIPLOMA = 'diploma';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'documents')]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $relatedUser = null;

    #[ORM\Column(length: 128)]
    private ?string $name = null;

    #[ORM\Column(type: Types::SIMPLE_ARRAY, nullable: true)]
    private array $files = [];

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?DateTimeInterface $uploadedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRelatedUser(): ?User
    {
        return $this->relatedUser;
    }

    public function setRelatedUser(?User $relatedUser): self
    {
        $this->relatedUser = $relatedUser;

        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getFiles(): array
    {
        return array_filter($this->files);
    }

    public function setFiles(array $files): self
    {
        $cleanFiles = [];
        foreach ($files as $file) {
            if (is_array($file)) {
                // Разворачиваем массив, если он пришел из формы
                if (!empty($file['file'])) {
                    $cleanFiles[] = $file['file']; // UploadedFile
                } elseif (!empty($file['path'])) {
                    $cleanFiles[] = $file['path']; // Строка (tmp/ или documents/)
                }
            } elseif ($file instanceof \Symfony\Component\HttpFoundation\File\File) {
                $cleanFiles[] = $file;
            } elseif (is_string($file) && trim($file) !== '') {
                $cleanFiles[] = $file;
            }
        }

        $this->files = $cleanFiles;

        return $this;
    }

    public function getUploadedAt(): ?DateTimeInterface
    {
        return $this->uploadedAt;
    }

    public function setUploadedAt(?DateTimeInterface $uploadedAt): self
    {
        $this->uploadedAt = $uploadedAt;

        return $this;
    }
}
