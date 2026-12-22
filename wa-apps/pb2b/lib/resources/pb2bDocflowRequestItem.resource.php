<?php

class pb2bDocflowRequestItemResource extends pb2bBaseJsonResource
{
    public function toArray(): array
    {
        $item = $this->resource;
        $link = $item->getProviderFileLink();
        $file = $link?->getFile();

        return array(
            'id' => (int) $item->id,
            'reviewer_name' => $item->data['reviewer_name'],
            'reviewer_comment' => $item->data['reviewer_comment'],
            'has_template' => !empty($item->data['reviewer_file_link_id']),
            'status' => $item->getStatus()->toArray(),
            'rejection_reason' => $item->getRejectionReason(),
            'can_upload' => $item->canUploadFromProvider(),
            'provider_comment' => $item->data['provider_comment'],
            'file' => $file ? array('name' => $link->data['filename'], 'size' => $file->data['size']) : null,
        );
    }
}
