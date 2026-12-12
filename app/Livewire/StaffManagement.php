<?php

namespace App\Livewire;

use App\Actions\Staff\InviteStaff;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class StaffManagement extends Component
{
    use WithPagination;
    use AuthorizesRequests;

    #[Url]
    public string $search = '';

    public bool $showModal = false;
    public string $name = '';
    public string $email = '';

    public bool $showDeactivateModal = false;
    public ?int $deactivatingUserId = null;

    protected function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
        ];
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function openCreateModal(): void
    {
        $this->authorize('create', User::class);

        $this->resetValidation();
        $this->reset(['name', 'email']);
        $this->showModal = true;
    }

    public function createStaff(InviteStaff $inviteStaff): void
    {
        $this->authorize('create', User::class);

        $validated = $this->validate();

        [$staff, $sent] = $inviteStaff->invite(Auth::user(), $validated['name'], $validated['email']);

        if ($sent) {
            session()->flash('message', "Staff account created. An invitation email was sent to {$staff->email}.");
        } else {
            session()->flash('error', "Staff account created, but the invitation email to {$staff->email} could not be sent. Use \"Resend invitation\" to try again.");
        }

        $this->reset(['name', 'email']);
        $this->resetValidation();
        $this->showModal = false;
    }

    public function resendInvitation(int $id, InviteStaff $inviteStaff): void
    {
        $user = User::findOrFail($id);
        $this->authorize('update', $user);

        if (! $user->isStaff() || ! $user->hasPendingInvitation() || ! $user->is_active) {
            session()->flash('error', 'This account has no pending invitation.');
            return;
        }

        if ($inviteStaff->send($user, Auth::user())) {
            session()->flash('message', "A new invitation email was sent to {$user->email}.");
        } else {
            session()->flash('error', "The invitation email to {$user->email} could not be sent. Please try again.");
        }
    }

    public function confirmDeactivate(int $id): void
    {
        $user = User::findOrFail($id);
        $this->authorize('delete', $user);

        if ($user->isOwner()) {
            session()->flash('error', 'Cannot deactivate an owner account.');
            return;
        }

        $this->deactivatingUserId = $user->id;
        $this->showDeactivateModal = true;
    }

    public function toggleUserStatus(int $id): void
    {
        $user = User::findOrFail($id);
        $this->authorize('update', $user);

        if ($user->isOwner()) {
            session()->flash('error', 'Cannot alter owner account status.');
            return;
        }

        $user->is_active = !$user->is_active;
        $user->save();

        $statusStr = $user->is_active ? 'activated' : 'deactivated';
        session()->flash('message', "User account {$user->name} has been {$statusStr}.");
    }

    public function deactivateStaff(): void
    {
        if ($this->deactivatingUserId) {
            $user = User::findOrFail($this->deactivatingUserId);
            $this->authorize('delete', $user);

            if ($user->isOwner()) {
                session()->flash('error', 'Cannot deactivate an owner account.');
                $this->showDeactivateModal = false;
                $this->deactivatingUserId = null;
                return;
            }

            // Soft delete user to preserve foreign key & historical integrity of stock movements
            $user->is_active = false;
            $user->save();
            $user->delete();

            session()->flash('message', 'Staff account deactivated & soft deleted. Historical stock audit movements remain intact.');
        }

        $this->showDeactivateModal = false;
        $this->deactivatingUserId = null;
    }

    #[Layout('layouts.app')]
    public function render(): View
    {
        $this->authorize('viewAny', User::class);

        $query = User::withTrashed()
            ->where('role', 'staff')
            ->latest();

        if (!empty($this->search)) {
            $query->where(function ($q) {
                $q->where('name', 'like', '%' . $this->search . '%')
                  ->orWhere('email', 'like', '%' . $this->search . '%');
            });
        }

        return view('livewire.staff-management', [
            'staffMembers' => $query->paginate(10),
        ]);
    }
}
