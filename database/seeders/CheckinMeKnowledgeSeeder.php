<?php

namespace Database\Seeders;

use App\Models\PolicyChunk;
use Illuminate\Database\Seeder;

/**
 * Verified CheckinMe knowledge used by Solve AI.
 *
 * Every entry below is derived from functionality that actually exists in the
 * DAP-client and DAP-server codebase (routes, pages, and business rules). When
 * official CheckinMe documentation becomes available, add or update chunks here
 * instead of teaching the model from guesswork.
 */
class CheckinMeKnowledgeSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->chunks() as $chunk) {
            PolicyChunk::updateOrCreate(
                [
                    'policy_id' => $chunk['policy_id'],
                    'project_id' => null,
                ],
                [
                    'title' => $chunk['title'],
                    'content' => $chunk['content'],
                    'keywords' => $chunk['keywords'],
                    'version' => '2026-12',
                ],
            );
        }
    }

    /**
     * @return array<int, array{policy_id: string, title: string, content: string, keywords: array<int, string>}>
     */
    private function chunks(): array
    {
        return [
            [
                'policy_id' => 'CM-OVERVIEW-01',
                'title' => 'CheckinMe platform overview',
                'content' => 'The CheckinMe operations platform is a daily action planning and customer success system. It combines a daily metrics dashboard, weekly action plans, requirement request forms, AI assistants (Solve AI, Flowchart Analyze, and the AI requirement generator), Telegram reporting, and role-based administration. Users record daily training, onboarding, and graduation activity, review scores and leaderboards, plan the week, and submit customer requirements to the IT team.',
                'keywords' => ['checkinme', 'overview', 'platform', 'daily action plan', 'customer success', 'operations', 'system'],
            ],
            [
                'policy_id' => 'CM-AUTH-01',
                'title' => 'Accounts, login, and roles',
                'content' => 'Users register and sign in with email and password. Authenticated requests use a Bearer token issued by the API (Laravel Sanctum). The platform has three access levels: regular user, admin, and super admin. Admin-only pages cover team and company reporting. Super-admin-only pages cover user management, departments, audit logs, announcements, integrations, active sessions, and security settings. Admins can reset a user password, and users can log out, which revokes the current token.',
                'keywords' => ['login', 'register', 'account', 'password', 'role', 'admin', 'super admin', 'token', 'authentication', 'access'],
            ],
            [
                'policy_id' => 'CM-DASH-01',
                'title' => 'Daily metrics dashboard',
                'content' => 'The dashboard shows daily activity for a selected year, month, and week. Metrics are grouped into Training, Onboarding, and Graduated. Training tracks completed trainings, expected trainings, and cancelled or postponed trainings. Onboarding tracks company information, system analysis (80%), HR configuration, provided lesson path, and successful onboarding. Graduated tracks certificates provided, HR policies provided, and books provided. The dashboard also shows key metric totals and a member leaderboard for the selected period.',
                'keywords' => ['dashboard', 'daily metrics', 'training', 'onboarding', 'graduated', 'leaderboard', 'score', 'kpi', 'report'],
            ],
            [
                'policy_id' => 'CM-DASH-02',
                'title' => 'Scoring rules',
                'content' => 'Daily scores use fixed weights. Training: completed training = 3 points, cancelled or postponed = -1 point. Onboarding: company information = 1, system analysis = 2, configure HR = 2, provide lesson path = 2, successful onboarding = 5. Graduated: certificate provided = 3, HR policy provided = 2, book provided = 2. The daily total is Training + Onboarding + Graduated. The leaderboard ranks members by total points for the selected period.',
                'keywords' => ['scoring', 'points', 'weights', 'formula', 'ranking', 'leaderboard', 'calculation'],
            ],
            [
                'policy_id' => 'CM-WEEKLY-01',
                'title' => 'Weekly action plan structure',
                'content' => 'A weekly action plan is stored per year, month, and week number. If a plan does not exist for the selected week, the system creates it automatically. Weeks start on Monday and Sunday is treated as a holiday. The planner shows daily rows from Monday to Saturday. Week 1 starts on the first Monday of the month, and a fifth week is available only when the month actually contains it.',
                'keywords' => ['weekly plan', 'week', 'monday', 'sunday', 'holiday', 'calendar', 'action plan', 'fifth week'],
            ],
            [
                'policy_id' => 'CM-WEEKLY-02',
                'title' => 'Weekly plan actions and exports',
                'content' => 'Users can edit daily plan rows, save the week with a retrospective summary, export the plan as PDF or PNG, and send the weekly or daily report to Telegram. Saved weekly plans keep their daily rows, summary, and dates. The Telegram send action uses the generated image and the selected week number.',
                'keywords' => ['save week', 'retrospective', 'export', 'pdf', 'png', 'telegram', 'weekly report', 'daily report'],
            ],
            [
                'policy_id' => 'CM-DOC-01',
                'title' => 'Requirement request form fields',
                'content' => 'The requirement request form captures Company, Business Type, Code, Package, Request Name, Position, Request Date, Salesperson, Usage, and Important level. The requirement body contains Requirement Summary, Impact of the Requirement, Purpose, and Proposed Solution by Clients. The printable form includes sign-offs for Prepared By, Confirmed By, Checked By, and Approved By.',
                'keywords' => ['requirement', 'request form', 'company', 'business type', 'package', 'salesperson', 'sign off', 'approval'],
            ],
            [
                'policy_id' => 'CM-DOC-02',
                'title' => 'Requirement records and AI generation',
                'content' => 'Requirement requests can be created, viewed, edited, deleted, searched by company code or request name, and listed newest first. Users only see their own records. A saved requirement can be sent to Telegram. The AI requirement generator accepts an idea in Khmer or English and drafts the Requirement Summary, Impact of the Requirement, Purpose, and Proposed Solution fields for the user to review before saving.',
                'keywords' => ['requirement records', 'crud', 'search', 'telegram', 'ai requirement generator', 'khmer', 'english', 'draft'],
            ],
            [
                'policy_id' => 'CM-FLOW-01',
                'title' => 'Flowchart Analyze',
                'content' => 'Flowchart Analyze turns a written process description into a structured flowchart. Inputs are title, subtitle, purpose and goal, problems and constraints, ideas or steps, and target platforms or roles. The generated result can contain multiple pages and lanes, can be edited as text, and can be exported or downloaded as an image. It uses the user Gemini API key stored in the browser.',
                'keywords' => ['flowchart', 'process', 'diagram', 'lanes', 'pages', 'export', 'workflow', 'flow chart'],
            ],
            [
                'policy_id' => 'CM-AI-01',
                'title' => 'Solve AI assistant',
                'content' => 'Solve AI is a business analyst assistant for the CheckinMe System. It supports normal conversation, discussion of customer concerns, clarification of incomplete ideas, analysis of a requirement, and generation of a professional IT requirement for developers. It answers only from verified CheckinMe knowledge and says when information is unavailable. It does not require project selection and it does not analyze source code. Users provide their own Gemini API key through API Key Settings.',
                'keywords' => ['solve ai', 'assistant', 'business analyst', 'discuss', 'analyze requirement', 'generate requirement', 'it requirement', 'gemini', 'api key'],
            ],
            [
                'policy_id' => 'CM-ADMIN-01',
                'title' => 'Admin capabilities',
                'content' => 'Admins can list users, reset a user password, view the team overview, view the company summary, view a member plan, view team report summaries, save company summary notes, read and toggle Telegram auto alerts, view system settings, and enable or disable Telegram for a user. Admins can also send an instant Telegram test reminder to a user.',
                'keywords' => ['admin', 'manage users', 'reset password', 'team overview', 'company summary', 'member plan', 'team reports', 'system settings'],
            ],
            [
                'policy_id' => 'CM-ADMIN-02',
                'title' => 'Super admin capabilities',
                'content' => 'Super admins can view platform overview and settings, manage departments, read audit logs, manage announcements, check system health, test integrations, list and revoke active sessions, and update security settings. They can change a user role, delete a user, and clear a Telegram link.',
                'keywords' => ['super admin', 'departments', 'audit log', 'announcements', 'health', 'integrations', 'sessions', 'security settings', 'role'],
            ],
            [
                'policy_id' => 'CM-TELEGRAM-01',
                'title' => 'Telegram integration',
                'content' => 'A signed-in user can generate a Telegram link to connect their account. Connected users can receive daily and weekly plan images, automatic alerts, and test reminders. Telegram delivery requires the user to have linked a chat ID. Admins control auto alerts, and super admins can clear a Telegram link.',
                'keywords' => ['telegram', 'link account', 'chat id', 'alerts', 'notifications', 'daily image', 'weekly image', 'reminder'],
            ],
            [
                'policy_id' => 'CM-SEC-01',
                'title' => 'Security and API key handling',
                'content' => 'API routes require an authenticated Bearer token. Admin and super-admin routes are protected by role middleware. Sensitive actions are written to audit logs, and super admins can review and revoke active sessions. Gemini API keys used by AI features are stored only in the user browser and sent per request in the X-Gemini-Api-Key header. The server does not store the key, never logs it, and never returns it in an error message.',
                'keywords' => ['security', 'api key', 'gemini', 'audit', 'session', 'bearer token', 'privacy', 'header'],
            ],
            [
                'policy_id' => 'CM-FAQ-01',
                'title' => 'Frequently asked questions',
                'content' => 'How do I plan my week? Open Weekly Plan, choose the year, month, and week, fill the daily rows, then save the week. Where do I see my score? The Dashboard shows training, onboarding, and graduated points plus the leaderboard. How do I submit a requirement? Use the Requirement Request form, or ask Solve AI to help draft it first. Can Solve AI build or deploy features? No. It clarifies, analyzes, and writes requirements for the IT team. Does Solve AI need a project? No. It works without project selection.',
                'keywords' => ['faq', 'how to', 'help', 'weekly plan', 'score', 'submit requirement', 'project'],
            ],
        ];
    }
}
