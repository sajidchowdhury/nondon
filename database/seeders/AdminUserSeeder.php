<?php

namespace Database\Seeders;

use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class AdminUserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * Creates the initial Main Branch Admin user.
     * This user has full access to all modules and branches.
     *
     * Default credentials (change immediately after first login):
     *   Username: admin
     *   Password: Nondon@2025
     */
    public function run(): void
    {
        $mainBranch = Branch::where('code', 'M')->first();

        if (! $mainBranch) {
            $this->command->error('Main Branch not found. Run BranchSeeder first.');

            return;
        }

        $adminRole = Role::where('name', 'main_branch_admin')->first();

        if (! $adminRole) {
            $this->command->error('Main Branch Admin role not found. Run RolePermissionSeeder first.');

            return;
        }

        // On a public server the documented default is a door left ajar, so a
        // private password can be supplied once (config/nondon.php →
        // NONDON_ADMIN_PASSWORD). Whatever is used, the first login forces a
        // change (force_password_change below).
        $customPassword = config('nondon.seed_admin_password');
        $password = is_string($customPassword) && $customPassword !== '' ? $customPassword : 'Nondon@2025';

        $user = User::firstOrCreate(
            ['username' => 'admin'],
            [
                'email' => 'admin@nondon.local',
                'full_name' => 'System Administrator',
                'password_hash' => Hash::make($password),
                'assigned_branch_id' => $mainBranch->id,
                'is_online_channel' => false,
                'is_active' => true,
                'force_password_change' => true, // Force change on first login
            ]
        );

        $user->assignRole($adminRole);
        $user->update(['active_role_id' => $adminRole->id]);

        $this->command->info('Admin user created:');
        $this->command->info('  Username: admin');

        if ($password === 'Nondon@2025') {
            $this->command->info('  Password: Nondon@2025');
            $this->command->warn('  Please change the password immediately after first login.');
        } else {
            $this->command->info('  Password: the one set in NONDON_ADMIN_PASSWORD');
            $this->command->warn('  Now empty NONDON_ADMIN_PASSWORD in .env — it is not needed again.');
        }
    }
}
