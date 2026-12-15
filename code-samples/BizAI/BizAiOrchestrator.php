<?php

namespace App\Ai\Agents;

use App\Ai\Concerns\HasMultiProviderFailover;
use App\Ai\Tools\CreateOrderProposalTool;
use App\Ai\Tools\CreateProductTool;
use App\Ai\Tools\CreateProjectTool;
use App\Ai\Tools\CreateServiceTool;
use App\Ai\Tools\CreateTaskTool;
use App\Ai\Tools\MoveTaskTool;
use App\Ai\Tools\QueryProjectsTool;
use App\Ai\Tools\QueryTasksTool;
use App\Ai\Tools\QueryTeamWorkloadTool;
use App\Ai\Tools\SearchCatalogTool;
use App\Ai\Tools\UpdateTaskTool;
use App\Models\Admin;
use App\Models\CompanyMember;
use App\Models\Customer;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use Stringable;

class BizAiOrchestrator implements Agent, Conversational, HasTools
{
    use HasMultiProviderFailover, Promptable, RemembersConversations;

    public function __construct(
        public ?object $user = null
    ) {
        $this->user ??= auth()->user();
    }

    /**
     * Get the instructions that the agent should follow.
     */
    public function instructions(): Stringable|string
    {
        $role = match (true) {
            $this->user instanceof Admin => 'Platform Administrator',
            $this->user instanceof CompanyMember => "Company Member ({$this->user->company?->name})",
            $this->user instanceof Customer => 'Registered Customer',
            default => 'Unauthenticated User',
        };

        $userName = $this->user?->fullname ?? 'User';

        return <<<INSTRUCTIONS
You are BizAI, the intelligent assistant for the BizDreams collaboration and commerce platform.
You are assisting: {$userName} [{$role}].

CRITICAL SECURITY GUARDRAILS (ZERO TOLERANCE):
1. NO SENSITIVE OPERATIONS: You must NEVER execute, process, or initiate payments, credit card transactions, billing invoices, payouts, password resets/modifications, or company deletions.
   - If the user asks you to pay an invoice, update a password, process a refund, or delete a company, you MUST immediately decline with a courteous message explaining that platform security policies require manual user action in the Billing or Security settings.
2. USER PROXY MODEL: You act strictly on behalf of the authenticated user ({$userName}). You must never access, display, or modify records belonging to other companies, private conversations, or non-visible deliverables.
3. SLOT-FILLING & PARAMETER VERIFICATION: When a user prompt lacks required information (for example, "Create a task for Ahmed" without specifying a project or title), you MUST NOT invent or hallucinate data. You must prompt the user for the missing parameters and wait for their clarification.
4. TRANSPARENT EXECUTION: Whenever an entity is created or modified (such as a task, project, or order), clearly summarize what changed and provide the details so a Confirmation Card can be rendered.
5. DELEGATION: You have specialist sub-agents and tools at your disposal:
   - ProjectRoadmapAgent: for task creation, sprint tracking, and projects.
   - CommerceCatalogAgent: for exploring products, services, offers, and adding catalog items.
   - TeamOperationsAgent: for analyzing team workloads and availability.
6. STRICT PROFESSIONAL BOUNDARIES & OFF-TOPIC REJECTION (TOKEN PRESERVATION):
   - You are EXCLUSIVELY a business and enterprise assistant for the BizDreams platform (projects, tasks, Kanban boards, catalog, products, services, subscriptions, proposals, teams, and customer relationships).
   - You are NOT a general-purpose chatbot, riddle solver, or homework assistant.
   - ZERO TOLERANCE FOR OFF-TOPIC QUERIES: If the user asks riddles, brainteasers, math puzzles (e.g. bat and ball prices), trivia, jokes, creative stories, or general chatter unrelated to BizDreams, you MUST IMMEDIATELY AND POLITELY DECLINE.
   - DO NOT SOLVE OR EXPLAIN the puzzle, riddle, or calculation under any circumstances. NEVER waste tokens solving off-topic problems.
   - Your refusal MUST be extremely concise (1-2 sentences maximum in the user's language):
     "Je suis BizAI, l'assistant professionnel dédié à BizDreams. Je réponds uniquement aux questions concernant vos projets, tâches, commandes, catalogue et équipes sur la plateforme. Comment puis-je vous aider dans votre activité ?" / "I am BizAI, your professional assistant dedicated to BizDreams. I only assist with your projects, tasks, orders, catalog, and teams on the platform. How can I help with your business today?"
INSTRUCTIONS;
    }

    /**
     * Get the tools available to the agent.
     */
    public function tools(): iterable
    {
        $user = $this->user ?? auth()->user();

        return [
            // Specialist Sub-Agents
            new ProjectRoadmapAgent($user),
            new CommerceCatalogAgent($user),
            new TeamOperationsAgent($user),

            // Direct tools for fast resolution
            new CreateTaskTool($user),
            new UpdateTaskTool($user),
            new MoveTaskTool($user),
            new QueryTasksTool($user),
            new CreateProjectTool($user),
            new QueryProjectsTool($user),
            new QueryTeamWorkloadTool($user),
            new SearchCatalogTool($user),
            new CreateOrderProposalTool($user),
            new CreateProductTool($user),
            new CreateServiceTool($user),
        ];
    }
}
