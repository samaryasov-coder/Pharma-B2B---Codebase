<?php

class pb2bCompanyModel extends pb2bWaproModel
{
    protected $table = 'pb2b_company';

    public function lockById(int $id): void
    {
        $this->query('SELECT id FROM ' . $this->table . ' WHERE id = i:id FOR UPDATE', array('id' => $id));
    }

    public function getByContact($contact_id): ?pb2bCompany
    {
        $data = $this->getByField('contact_id', $contact_id);
        $company = new pb2bCompany($data['id'] ?? null);
        return $company['id'] ? $company :  null;
    }
}