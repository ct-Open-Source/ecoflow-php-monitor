<?php

namespace EcoFlow;

class FieldDefinition
{
    /**
     * Felddefinitionen.
     */
    private array $fields;

    public function __construct()
    {
        $this->fields = require __DIR__ . '/../config/fields.php';
    }

    /**
     * Liefert alle Felddefinitionen.
     */
    public function all(): array
    {
        return $this->fields;
    }

    /**
     * Liefert eine einzelne Felddefinition.
     */
    public function get(string $name): ?array
    {
        return $this->fields[$name] ?? null;
    }

    /**
     * Existiert das Feld?
     */
    public function has(string $name): bool
    {
        return isset($this->fields[$name]);
    }

    /**
     * Liefert nur exportierbare Felder.
     */
    public function exportFields(): array
    {
        return array_filter(
            $this->fields,
            fn(array $field) => ($field['export'] ?? false) === true
        );
    }

    /**
     * Liefert alle Felder einer Gruppe.
     */
    public function byGroup(string $group): array
    {
        return array_filter(
            $this->fields,
            fn(array $field) => ($field['group'] ?? '') === $group
        );
    }

    /**
     * Liefert die CSV-Überschrift.
     */
    public function csvHeader(): array
    {
        $header = [
            'Zeit'
        ];

        foreach ($this->exportFields() as $field) {

            $title = $field['label'];

            if (!empty($field['unit'])) {
                $title .= ' (' . $field['unit'] . ')';
            }

            $header[] = $title;
        }

        return $header;
    }
}