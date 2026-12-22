<?php

class pb2bTenderCriterionResource extends pb2bBaseJsonResource
{
    protected array $casts = array(
        'int' => array('id', 'is_mandatory', 'sort'),
        'string' => array('name', 'type', 'description', 'confirmation_text'),
    );

    public function toArray(): array
    {
        $row = $this->resource;
        return array(
            'id' => $row['id'] ?? 0,
            'name' => $row['name'] ?? '',
            'type' => $row['type'] ?? '',
            'is_mandatory' => !empty($row['is_mandatory']),
            'description' => $row['description'] ?? '',
            'confirmation_text' => $row['confirmation_text'] ?? '',
            'sort' => $row['sort'] ?? 0,
        );
    }
}
