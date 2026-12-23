<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Services\Rbac\RbacService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Phase 8: Advanced RBAC Permission Form Request
 *
 * Validates parameters for granting/revoking permissions and role management.
 */
class PermissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }

        return app(RbacService::class)->can($user, 'users.manage');
    }

    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'role' => ['sometimes', 'string', 'in:SuperAdmin,TenantAdmin,NocEngineer,ResellerAgent,Reseller,BillingAuditor,BillingClerk,HrManager'],
            'permission' => ['sometimes', 'string'],
            'action' => ['sometimes', 'string', 'in:grant,revoke'],
        ];
    }

    public function messages(): array
    {
        return [
            'role.in' => 'Invalid role.',
            'action.in' => 'The action must be grant or revoke.',
        ];
    }
}
