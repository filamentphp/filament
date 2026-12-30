<?php

namespace Filament\Actions;

class ActionReceiptIdentity
{
    public readonly string $guard;

    public readonly string $requesterType;

    public readonly string $requesterId;

    public readonly ?string $panel;

    public readonly ?string $tenantType;

    public readonly ?string $tenantId;

    /**
     * @internal
     *
     * @param  array{requester: array{string, string, string}, panel: ?string, tenant: array{string, int | string} | null}  $scope
     */
    public function __construct(
        array $scope,
        public readonly ?string $resource,
        public readonly string $action,
        public readonly ?string $target,
        public readonly ?string $mount = null,
    ) {
        [$this->guard, $this->requesterType, $this->requesterId] = $scope['requester'];
        $this->panel = $scope['panel'];
        $this->tenantType = $scope['tenant'][0] ?? null;
        $this->tenantId = isset($scope['tenant']) ? (string) $scope['tenant'][1] : null;
    }
}
