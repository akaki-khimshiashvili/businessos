<?php

namespace App\Enums;

enum AuthEventType: string
{
    case Registered = 'registered';
    case LoginSucceeded = 'login_succeeded';
    case LoginFailed = 'login_failed';
    case LoginThrottled = 'login_throttled';
    case AccountLocked = 'account_locked';
    case LoginCodeSent = 'login_code_sent';
    case LoginCodeFailed = 'login_code_failed';
    case EmailCodeSent = 'email_code_sent';
    case EmailCodeFailed = 'email_code_failed';
    case EmailVerified = 'email_verified';
    case Logout = 'logout';
    case LogoutAllDevices = 'logout_all_devices';
    case PasswordResetRequested = 'password_reset_requested';
    case PasswordResetCompleted = 'password_reset_completed';
    case InviteCreated = 'invite_created';
    case InviteRevoked = 'invite_revoked';
    case InviteAccepted = 'invite_accepted';
    case MemberRemoved = 'member_removed';
    case AdminLoginSucceeded = 'admin_login_succeeded';
    case AdminLoginFailed = 'admin_login_failed';
    case AdminLogout = 'admin_logout';
}
