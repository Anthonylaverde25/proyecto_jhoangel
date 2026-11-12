<?php

declare(strict_types=1);

namespace App\Application\UseCases\Auth;

use App\Application\DTOs\UserAuthResult;
use App\Application\Mappers\UserMapper;
use App\Core\Entities\CompanyEntity;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\ICompanyRepository;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class LoginUseCase
{
    public function __construct(
        private readonly ICompanyRepository $companyRepository,
        private readonly IAccessControl $accessControl,
    ) {}

    public function __invoke(array $credentials): UserAuthResult
    {
        if (!Auth::attempt($credentials)) {
            throw ValidationException::withMessages([
                'email' => ['Las credenciales proporcionadas son incorrectas.'],
            ]);
        }

        /** @var User $userModel */
        $userModel = Auth::user();
        
        $companies = $this->getCompaniesForUser($userModel->id);
        
        // Crear Token
        $token = $userModel->createToken('auth_token')->plainTextToken;

        // Mapear Usuario a Entidad
        $userEntity = UserMapper::toEntity($userModel);

        return new UserAuthResult(
            user: $userEntity,
            accessToken: $token,
            companies: $companies
        );
    }

    /**
     * The member's companies, each with the role and the effective permissions it holds there,
     * so the SPA can mirror what the API allows in whichever company is active.
     *
     * @return list<CompanyEntity>
     */
    public function getCompaniesForUser(int $userId): array
    {
        $companies = $this->companyRepository->getForUser($userId);

        foreach ($companies as $company) {
            $company->setPermissions($this->accessControl->permissionsFor($userId, (int) $company->getId())->toArray());
        }

        return $companies;
    }
}
