<?php

namespace InventoryApp\Application\Identity\UseCases;

use InventoryApp\Domain\Identity\Repositories\UserRepositoryInterface;
use InventoryApp\Domain\Identity\ValueObjects\TenantId;
use InventoryApp\Infrastructure\Identity\ApiTokenService;
use DomainException;

class AuthenticateUser
{
    private UserRepositoryInterface $userRepository;
    private ApiTokenService $tokenService;

    public function __construct(UserRepositoryInterface $userRepository, ApiTokenService $tokenService)
    {
        $this->userRepository = $userRepository;
        $this->tokenService   = $tokenService;
    }

    /**
     * Verify credentials and return a signed API token on success.
     *
     * @return string  The bearer token to include in subsequent requests
     * @throws DomainException on invalid credentials or inactive account
     */
    public function execute(string $email, string $password, string $tenantIdValue): string
    {
        $tenantId = new TenantId($tenantIdValue);
        $user     = $this->userRepository->findByEmail($email, $tenantId);

        if (!$user || !$user->verifyPassword($password)) {
            throw new DomainException("Invalid credentials.");
        }
        // Checked after the password, so a stranger cannot learn which accounts exist.
        if (!$user->isActive()) {
            throw new DomainException("Account is deactivated. Contact your administrator.");
        }

        return $this->tokenService->issue($user->getId(), $user->getTenantId()->getValue());
    }
}
