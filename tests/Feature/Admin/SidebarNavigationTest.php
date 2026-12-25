<?php

use App\Models\User;

it('opens System on reminders and keeps Gifts separate', function (): void {
    $admin = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
    $this->actingAs($admin)->withoutVite()->get(route('admin.gst-reminders.index'))
        ->assertOk()->assertSeeInOrder(['Dashboard', 'Website Orders', 'ITR Filing', 'GST Registration', 'GST Return', 'Other Apps', 'Incomplete Apps', 'People', 'Agents', 'Agent Creators', 'Team Members', 'Management', 'Services', 'Gifts', '</details>', '<details class="sb-has-submenu" open', 'System', 'GST reminders', 'Coupons', 'Pages', 'Tab Badges', 'Bulk Passwords', 'System Health', 'Switch Portal', '</details>', '</details>', 'Marketing CRM', 'Leads', 'Marketers'], false);
});

it('keeps restricted links hidden for sub-admins', function (): void {
    $this->actingAs(User::factory()->create(['role' => 'SUB-ADMIN', 'is_active' => true]))
        ->withoutVite()->view('layouts.admin')->assertSee('Switch Portal')->assertDontSee('GST reminders')->assertDontSee('System Health');
});
