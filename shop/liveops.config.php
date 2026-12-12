<?php
declare(strict_types=1);

return [
    'features' => [
        'operations'        => ['label' => 'Operations Center', 'description' => 'Claims, limits, boosts, premium and order status in one place.'],
        'weekly'            => ['label' => 'Weekly Adventure Board', 'description' => 'Three capped weekly objectives based on existing counters.'],
        'world_boss'        => ['label' => 'World Boss', 'description' => 'Isolated deterministic boss encounters with world progress.'],
        'guild_projects'    => ['label' => 'Guild Projects', 'description' => 'Optional resource sinks for shared cosmetic goals.'],
        'arena_seasons'     => ['label' => 'Arena Seasons', 'description' => 'Level-banded seasonal standings and capped cosmetic rewards.'],
        'wardrobe'          => ['label' => 'Wardrobe & Showcase', 'description' => 'Web-only frames, banners and titles with no combat power.'],
        'returnee'          => ['label' => 'Returnee Journey', 'description' => 'A safe web journey after fourteen days away from the hub.'],
        'mentorship'        => ['label' => 'Mentorship', 'description' => 'One mentor relationship with cosmetic completion rewards.'],
        'hellevator_board'  => ['label' => 'Hellevator Board', 'description' => 'Guild role signup without changing Hellevator progression.'],
        'event_pass'        => ['label' => 'Event Pass', 'description' => 'Free and supporter cosmetic tracks; no stat rewards.'],
        'profiles'          => ['label' => 'Profiles & Build Planner', 'description' => 'Public showcase and non-binding stat planning.'],
        'surveys'           => ['label' => 'Surveys & Roadmap', 'description' => 'One verified vote per player and survey.'],
        'endless_tower'     => ['label' => 'Endless Tower', 'description' => 'Isolated web combat with daily attempt limits.'],
        'community_goals'   => ['label' => 'Community Goals', 'description' => 'World-local activity goals with participant cosmetics.'],
        'god_war'           => ['label' => 'War of Gods', 'description' => 'God Mayhem season overview using the existing normalized Influence system.'],
    ],
    'weekly_tasks' => [
        'quests'          => ['label' => 'Complete quests', 'metric' => 'questsdone', 'target' => 5],
        'arena_wins'      => ['label' => 'Win player fights', 'metric' => 'fightswon', 'target' => 10],
        'fortress_wins'   => ['label' => 'Win fortress fights', 'metric' => 'fortresswon', 'target' => 3],
        'hellevator'      => ['label' => 'Earn Hellevator points', 'metric' => 'hellevator_points', 'target' => 100],
    ],
    'world_boss' => [
        'max_hp' => 1000000000,
        'daily_attempts' => 3,
        'weakpoints' => ['str', 'dex', 'intel', 'wit', 'luck'],
    ],
    'guild_project' => [
        'target_points' => 10000,
        'daily_caps' => ['wood' => 5000000, 'stone' => 2500000, 'gold' => 1000000],
    ],
    'season' => ['epoch' => '2026-08-31 00:00:00 Europe/Istanbul', 'days' => 28],
    'tower' => ['daily_attempts' => 5, 'max_floor' => 250],
    'community_goal' => ['target_points' => 500],
    'event_pass' => [
        'tiers' => [25, 60, 110, 175, 250],
        'free_cosmetics' => ['pass_scout', 'pass_trail', 'pass_guardian', 'pass_banner', 'pass_champion'],
        'support_cosmetics' => ['support_sigil', 'support_frame', 'support_title', 'support_banner', 'support_crown'],
    ],
    'default_survey' => [
        'key' => 'roadmap_2026_q3',
        'question' => 'Which system should receive the next content expansion?',
        'options' => ['World Boss', 'Guild Projects', 'Arena Seasons', 'Endless Tower'],
    ],
];
