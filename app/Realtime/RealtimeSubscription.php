<?php

namespace App\Realtime;

use App\Support\Query\QueryDTO;

class RealtimeSubscription
{
    public function __construct(
        public readonly string $id,
        public readonly int $appId,
        public readonly int $collectionId,
        public readonly string $connectionId,
        public readonly string $channelToken,
        public readonly QueryDTO $queryDto,
        public readonly RealtimeCredentialReference $credential,
        public readonly string $createdAt,
    ) {}

    public function privateChannelName(): string
    {
        return 'private-'.$this->broadcastChannelName();
    }

    public function broadcastChannelName(): string
    {
        return 'realtime.'.$this->channelToken;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'app_id' => $this->appId,
            'collection_id' => $this->collectionId,
            'connection_id' => $this->connectionId,
            'channel_token' => $this->channelToken,
            'query_conditions' => $this->queryDto->conditions,
            'query_orders' => $this->queryDto->orders,
            'query_limit' => $this->queryDto->limit,
            'credential_type' => $this->credential->type,
            'credential_id' => $this->credential->id,
            'created_at' => $this->createdAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: $data['id'],
            appId: $data['app_id'],
            collectionId: $data['collection_id'],
            connectionId: $data['connection_id'],
            channelToken: $data['channel_token'],
            queryDto: new QueryDTO(
                conditions: $data['query_conditions'] ?? [],
                orders: $data['query_orders'] ?? [],
                limit: $data['query_limit'] ?? 20,
            ),
            credential: new RealtimeCredentialReference(
                type: $data['credential_type'],
                id: (int) $data['credential_id'],
            ),
            createdAt: $data['created_at'],
        );
    }
}
