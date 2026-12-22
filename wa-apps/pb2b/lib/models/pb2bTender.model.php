<?php

class pb2bTenderModel extends pb2bWaproModel
{
    protected $table = 'pb2b_tender';

    public function lockForUpdate(int $id): array
    {
        return $this->query('SELECT * FROM ' . $this->table . ' WHERE id = i:id FOR UPDATE', array('id' => $id))->fetch();
    }
}
