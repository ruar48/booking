import type { SkillLevel } from '@/lib/skill-level';
import type { SportValue } from '@/lib/sport';

export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: PaginationLink[];
    first_page_url: string;
    last_page_url: string;
    next_page_url: string | null;
    prev_page_url: string | null;
    path: string;
};

export type PaginationLink = {
    url: string | null;
    label: string;
    active: boolean;
};

export type OpenPlaySession = {
    id: number;
    title: string;
    description?: string | null;
    starts_at: string;
    ends_at?: string | null;
    registration_closes_at?: string | null;
    is_registration_closed?: boolean;
    location?: string | null;
    price_per_player?: number | null;
    max_players?: number | null;
    target_score: number;
    format: OpenPlayFormat;
    bracket_format: 'single_elimination' | 'double_elimination' | 'round_robin' | null;
    bracket_generation: 'automatic' | 'random' | 'manual';
    bracket_visible: boolean;
    team_size: 'singles' | 'doubles';
    skill_level?: string;
    registrations_count?: number;
    registrations?: OpenPlayRegistration[];
    matches?: OpenPlayMatch[];
    resources?: Pick<Resource, 'id' | 'name'>[];
};

/** Mirror of App\Enums\OpenPlayFormat. */
export type OpenPlayFormat = 'paddle_stacking' | 'bracket';

/** A player on a paddle-stacking board: in line, on a court or sitting out. */
export type StackPlayer = {
    /** The stack entry id. */
    id: number;
    playerId: number;
    name: string;
    avatar: string | null;
    gender: string | null;
    skillLevel: SkillLevel;
    /** 1 or 2 while playing a recorded game. */
    team: number | null;
    /** Stack entry id of the partner they are locked in with. */
    partnerId: number | null;
    /** When they joined the line; null unless waiting. */
    waitingSince: string | null;
    gamesPlayed: number;
    /** Waiting, but just finished a game: sits the next one out. */
    resting?: boolean;
    /** Won their game, and waits with their team to face the next winners. */
    winner?: boolean;
    /** Waited longer than the venue allows: plays in the next game they may. */
    overdue?: boolean;
    /** In the last draw but not picked: plays in the next game they may. */
    playsNext?: boolean;
    /** Staff's "Not yet": keeps their place, but isn't called. */
    onHold?: boolean;
    /** Waiting: extra games a latecomer is counted as having played. */
    gamesCredit?: number;
};

/** Registered but not stacked yet — staff only. */
export type UnstackedPlayer = {
    playerId: number;
    name: string;
    avatar: string | null;
    gender: string | null;
    skillLevel: SkillLevel;
    paid: boolean;
};

/** The game on a court right now. */
export type CurrentGame = {
    number: number;
    startedAt: string | null;
    score: [number, number] | null;
    /** More than one means mixed. */
    levels: SkillLevel[];
    /** Two teams that each just won on their court. */
    winnersMatch: boolean;
};

/** PaddleGameService::summary() — a finished paddle-stacking game. */
export type PaddleGame = {
    id: number;
    number: number;
    court: string | null;
    startedAt: string | null;
    completedAt: string | null;
    durationSeconds: number | null;
    score: [number, number] | null;
    /** 1 or 2; null without a score. */
    winner: number | null;
    levels: SkillLevel[];
    teams: { name: string; avatar: string | null; level: SkillLevel }[][];
};

/** App\Support\OpenPlayMatchingSettings. */
export type MatchingSettings = {
    mix_advanced_intermediate: boolean;
    mix_intermediate_beginner: boolean;
    prioritize_same_level: boolean;
    max_team_gap: number;
    auto_assign: boolean;
    allow_manual_assignment: boolean;
    allow_override: boolean;
    fewest_games_first: boolean;
    allow_back_to_back: boolean;
    average_latecomers: boolean;
    mix_all_levels: boolean;
    winners_play_winners: boolean;
    /** 0: no limit. */
    max_wait_minutes: number;
    mix_up_players: boolean;
};

/** Mirror of App\Enums\OpenPlayBoardStatus. */
export type OpenPlayBoardStatus = 'not_started' | 'live' | 'last_games' | 'ended';

/** App\Support\OpenPlayAnnouncementSettings. */
export type AnnouncementSettings = {
    enabled: boolean;
    /** Seconds before speaking. */
    delay: number;
    /** Seconds between sentences. */
    pause: number;
    rate: number;
    /** 10 to 100. */
    volume: number;
    repeat: number;
    full_names: boolean;
    say_result: boolean;
    say_court_call: boolean;
    say_next: boolean;
};

/** A player as the public display shows them. */
export type DisplayPlayer = {
    id: number;
    name: string;
    avatar: string | null;
    level: SkillLevel;
    team: number | null;
    /** Entry id of the partner they are locked in with. */
    partnerId: number | null;
    waitingSince: string | null;
    gamesPlayed: number;
};

export type DisplayQueuePlayer = DisplayPlayer & {
    nextUp: boolean;
    resting: boolean;
    winner: boolean;
    overdue: boolean;
    playsNext: boolean;
    onHold: boolean;
    gamesCredit: number;
};

export type DisplayCourt = {
    id: number;
    name: string;
    status: 'in_progress' | 'next_up' | 'available';
    game: CurrentGame | null;
    players: DisplayPlayer[];
    nextUp: DisplayPlayer[];
};

export type LeaderboardRow = {
    rank: number;
    name: string;
    avatar: string | null;
    games: number;
    wins: number;
    losses: number;
    winRate: number;
};

export type Leaderboards = Record<'session' | 'allTime', LeaderboardRow[]>;

/** OpenPlayDisplayService::current(). */
export type OpenPlayDisplay = {
    session: {
        id: number;
        title: string;
        location: string | null;
        startsAt: string | null;
        endsAt: string | null;
        status: OpenPlayBoardStatus;
    } | null;
    announcements: AnnouncementSettings;
    playersPerCourt: number;
    courts: DisplayCourt[];
    queue: DisplayQueuePlayer[];
    games: PaddleGame[];
    leaderboards: Leaderboards;
};

export type StackCourt = {
    id: number;
    name: string;
    players: StackPlayer[];
    game: CurrentGame | null;
};

/** OpenPlayStackService::board() — null for bracket sessions. */
export type OpenPlayStackBoard = {
    status: OpenPlayBoardStatus;
    /** 4 for doubles, 2 for singles: the size of each group called. */
    playersPerCourt: number;
    /** Whether players can stack their own paddle right now. */
    selfStackOpen: boolean;
    courts: StackCourt[];
    /** In line, in the order they would be called. */
    waiting: StackPlayer[];
    /** Entry ids of the groups the next free courts would get. */
    nextUp: number[][];
    /** Staff only. */
    sittingOut?: StackPlayer[];
    /** Staff only. */
    notStacked?: UnstackedPlayer[];
    /** Staff only: finished games, latest first. */
    games?: PaddleGame[];
    /** Staff only. */
    matching?: MatchingSettings;
    /** Staff only. */
    announcements?: AnnouncementSettings;
};

export type OpenPlayRegistration = {
    id: number;
    open_play_session_id: number;
    player_id: number;
    partner_player_id: number | null;
    payment_status: 'unpaid' | 'pending' | 'paid' | 'refunded' | 'failed';
    amount?: number | string | null;
    player?: Player;
    partner?: Player | null;
    group_lead_id?: number | null;
    group_members?: OpenPlayRegistration[];
    creator?: { id: number; name: string } | null;
    created_at?: string;
};

export type OpenPlayMatch = {
    id: number;
    open_play_session_id: number;
    entry1_id: number | null;
    entry2_id: number | null;
    entry1_score: number | null;
    entry2_score: number | null;
    winner_registration_id: number | null;
    round: number;
    bracket_position: number | null;
    bracket_side: 'winners' | 'losers' | 'final' | null;
    status: 'scheduled' | 'in_progress' | 'completed' | 'walkover' | 'forfeit' | 'cancelled';
    entry1?: OpenPlayRegistration | null;
    entry2?: OpenPlayRegistration | null;
    winner?: OpenPlayRegistration | null;
};

export type BookedSlot = {
    id: number | string;
    resource_id: number;
    starts_at: string;
    ends_at: string;
    resource?: Pick<Resource, 'id' | 'name'>;
    /** Set while the slot is held by an unpaid booking: when it opens up again if nobody pays. */
    held_until?: string | null;
};

/** A backend-provided dropdown option, so the UI can't drift from validation. */
export type SelectOption = {
    value: string;
    label: string;
};

export type WeatherIcon =
    | 'clear'
    | 'partly'
    | 'cloudy'
    | 'fog'
    | 'drizzle'
    | 'rain'
    | 'showers'
    | 'snow'
    | 'storm';

/** Keyed by "Y-m-d H:00" so an hourly booking slot can look up its own hour. */
export type HourForecast = {
    icon: WeatherIcon;
    label: string;
    temp: number;
    precipitation: number;
};

export type DayForecast = {
    icon: WeatherIcon;
    label: string;
    max: number;
    min: number;
    precipitation: number;
};

export type DateOverride = {
    id: number;
    date: string;
    is_closed: boolean;
    open_time: string | null;
    close_time: string | null;
    reason?: string | null;
};

export type Player = {
    id: number;
    user_id: number;
    skill_rating: number;
    experience_level: string;
    playing_hand?: string | null;
    gender?: string | null;
    birthdate?: string | null;
    age?: number | null;
    phone?: string | null;
    address?: string | null;
    emergency_contact_name?: string | null;
    emergency_contact_phone?: string | null;
    bio?: string | null;
    is_active: boolean;
    user?: { id: number; name: string; email: string; avatar?: string | null };
    rankings?: Ranking[];
    achievements?: PlayerAchievement[];
    coaches?: Coach[];
    created_at?: string;
    updated_at?: string;
};

export type Resource = {
    id: number;
    sport: SportValue;
    name: string;
    resource_number: string;
    surface_type: string;
    location_type: string;
    has_lighting: boolean;
    hourly_rate: number;
    // Charged from 6pm; null means hourly_rate applies all day.
    evening_rate?: number | null;
    // Charged on Saturday and Sunday; null means the weekday rates all week.
    weekend_hourly_rate?: number | null;
    // Weekend evenings; null means weekend_hourly_rate applies all day.
    weekend_evening_rate?: number | null;
    status: string;
    photos?: string[] | null;
    description?: string | null;
    metadata: Record<string, unknown> | null;
    bookings?: ResourceBooking[];
    created_at?: string;
    updated_at?: string;
};

/** One sport's hourly rate on the home page's rates card. */
export type SportRate = {
    sport: SportValue;
    label: string;
    /** Plural noun for its bookable resources: "courts", "tables". */
    unit: string;
    day: number;
    /** Null when the day rate applies all day. */
    evening: number | null;
    /** The courts don't all charge the same, so the rates are "from" prices. */
    varies: boolean;
    /** Saturday and Sunday; null when the same rates apply all week. */
    weekend: Pick<SportRate, 'day' | 'evening' | 'varies'> | null;
};

/** The home page's rates card (HomePageService::rates). */
export type VenueRates = {
    /** When the evening rate starts, e.g. "6 PM". */
    eveningFrom: string;
    sports: SportRate[];
    paddleRental: { amount: number; per: 'hour' | 'day'; from: boolean } | null;
};

export type ResourceBooking = {
    id: number;
    booking_group_id?: string | null;
    rescheduled_from_id?: number | null;
    resource_id: number;
    user_id: number;
    starts_at: string;
    ends_at: string;
    status: string;
    payment_status?: string;
    amount?: number;
    notes?: string | null;
    cancellation_reason?: string | null;
    approved_by?: number | null;
    created_by?: number | null;
    resource?: Resource;
    user?: { id: number; name: string; email: string };
    approver?: { id: number; name: string } | null;
    creator?: { id: number; name: string } | null;
    created_at?: string;
    updated_at?: string;
};

export type BookingStats = {
    upcoming: number;
    total: number;
    unpaid: number;
    unpaid_count?: number;
    paid: number;
    paid_count?: number;
    /** Six months of history per metric, oldest first, for the sparklines. */
    trends?: {
        upcoming: number[];
        total: number[];
        unpaid: number[];
        paid: number[];
    };
};

export type Tournament = {
    id: number;
    name: string;
    slug: string;
    description?: string | null;
    poster?: string | null;
    entry_fee: number;
    max_players: number;
    format: string;
    status: string;
    registration_opens_at?: string | null;
    registration_closes_at?: string | null;
    starts_at?: string | null;
    ends_at?: string | null;
    created_by?: number;
    creator?: { id: number; name: string };
    categories?: TournamentCategory[];
    registrations?: TournamentRegistration[];
    created_at?: string;
    updated_at?: string;
};

export type TournamentCategory = {
    id: number;
    tournament_id: number;
    name: string;
    description?: string | null;
};

export type TournamentRegistration = {
    id: number;
    tournament_id: number;
    player_id: number;
    player?: Player;
    status?: string;
    created_at?: string;
};

export type GameMatch = {
    id: number;
    tournament_id?: number | null;
    court_id?: number | null;
    player1_id: number;
    player2_id: number;
    winner_id?: number | null;
    status: string;
    result_type?: string | null;
    round?: string | null;
    scheduled_at?: string | null;
    started_at?: string | null;
    completed_at?: string | null;
    tournament?: Tournament | null;
    court?: Resource | null;
    player1?: Player;
    player2?: Player;
    winner?: Player | null;
    sets?: MatchSet[];
    referee?: { id: number; name: string } | null;
};

export type MatchSet = {
    id: number;
    set_number: number;
    player1_score: number;
    player2_score: number;
};

export type Ranking = {
    id: number;
    player_id: number;
    elo_rating: number;
    rank_position?: number;
    player?: Player;
};

/** day is JS/Carbon day-of-week (0 = Sunday); times are 24h "HH:mm". */
export type CoachSlot = {
    day: number;
    start: string;
    end: string;
};

export type Coach = {
    id: number;
    user_id: number | null;
    name: string;
    photo_url: string | null;
    phone?: string | null;
    bio?: string | null;
    years_experience: number;
    rate_per_hour?: string | null;
    specialties?: string[] | null;
    certifications?: string[] | null;
    availability?: CoachSlot[] | null;
    is_active: boolean;
    sort_order: number;
    user?: { id: number; name: string; email?: string };
    players?: Player[];
    training_sessions?: TrainingSession[];
};

/** A coach as shown on the public home page (built by CoachService). */
export type PublicCoach = {
    id: number;
    name: string;
    photo_url: string | null;
    phone: string | null;
    bio: string | null;
    specialties: string[];
    certifications: string[];
    years_experience: number;
    rate_per_hour: number | null;
    schedule: {
        day: number;
        label: string;
        slots: Pick<CoachSlot, 'start' | 'end'>[];
    }[];
    today_slots: Pick<CoachSlot, 'start' | 'end'>[];
    next_available_day: string | null;
};

export type TrainingSession = {
    id: number;
    coach_id: number;
    court_id?: number | null;
    title: string;
    description?: string | null;
    scheduled_at: string;
    duration_minutes: number;
    notes?: string | null;
    status: string;
    coach?: Coach;
    court?: Resource | null;
    attendance?: TrainingAttendance[];
    drills?: TrainingDrill[];
};

export type TrainingAttendance = {
    id: number;
    player_id: number;
    status: string;
    player?: Player;
};

export type TrainingDrill = {
    id: number;
    name: string;
    description?: string | null;
    duration_minutes?: number;
};

export type Announcement = {
    id: number;
    title: string;
    content: string;
    type: 'general' | 'open_play' | 'discount' | 'maintenance';
    open_play_session_id?: number | null;
    image_path?: string | null;
    image_source?: 'upload' | 'auto_qr' | null;
    image_url?: string | null;
    show_on_dashboard: boolean;
    show_on_home: boolean;
    show_on_player_portal: boolean;
    is_published: boolean;
    published_at?: string | null;
    created_at?: string;
    updated_at?: string;
};

/** The record kept with an online payment of what the customer agreed to. */
export type PaymentAgreement = {
    terms_version: string;
    privacy_version: string;
    policies: { id: number; title: string; version: number }[];
    ip: string | null;
    user_agent: string | null;
};

/** A checkout policy as the customer is shown it, with the version they agree to. */
export type CheckoutPolicy = {
    id: number;
    title: string;
    body: string;
    version: number;
};

export type Payment = {
    id: number;
    user_id: number;
    payable_type: string;
    payable_id: number;
    amount: number;
    status: string;
    payment_method?: string | null;
    paid_at?: string | null;
    flagged_at?: string | null;
    /** When the customer ticked "I agree" at online checkout. */
    agreed_at?: string | null;
    /** What they agreed to; only on the payment's detail page. */
    agreement?: PaymentAgreement | null;
    notes?: string | null;
    user?: { id: number; name: string; email: string };
    payable?: ResourceBooking | Tournament | Record<string, unknown>;
    created_at?: string;
    updated_at?: string;
};

export type PlayerAchievement = {
    id: number;
    title: string;
    description?: string | null;
    achieved_at?: string | null;
};

export type AuditLog = {
    id: number;
    user_id?: number | null;
    action: string;
    auditable_type?: string | null;
    auditable_id?: number | null;
    old_values?: Record<string, unknown> | null;
    new_values?: Record<string, unknown> | null;
    ip_address?: string | null;
    user_agent?: string | null;
    user?: { id: number; name: string; email: string } | null;
    created_at: string;
};

export type Setting = {
    id: number;
    group: string;
    key: string;
    value: unknown;
};

export type Policy = {
    id: number;
    title: string;
    slug: string;
    placement: 'checkout' | 'court_rules' | 'general';
    /** Court rules only: the sport they apply to, or null for every sport. */
    sport?: SportValue | null;
    body: string;
    is_active: boolean;
    version: number;
    sort_order: number;
    updated_by?: number | null;
    updatedBy?: { id: number; name: string } | null;
    created_at?: string;
    updated_at?: string;
};

/** Policy::courtRuleBook(): house rules for every sport, plus each sport's own. */
export type CourtRuleBook = {
    general: string[];
    sports: Partial<Record<SportValue, string[]>>;
};

export type GalleryPhoto = {
    id: number;
    gallery_category_id: number | null;
    url: string;
    caption: string | null;
    created_at: string;
};

export type GalleryCategory = {
    id: number;
    name: string;
    photos_count?: number;
};

/** One section of the public Photos tab; id null = uncategorized photos. */
export type GallerySection = {
    id: number | null;
    name: string;
    photos: GalleryPhoto[];
};

export type VenueProfile = {
    description?: string | null;
    phone?: string | null;
    email?: string | null;
    website?: string | null;
    address_line_1?: string | null;
    // Exact map pin; the address is geocoded when these are missing.
    latitude?: number | string | null;
    longitude?: number | string | null;
    city?: string | null;
    state?: string | null;
    postal_code?: string | null;
    country?: string | null;
    amenities?: string[] | null;
    gallery?: string[] | null;
    // Social profile links; the home footer shows an icon only for those set.
    facebook?: string | null;
    instagram?: string | null;
    youtube?: string | null;
};

export type UserSession = {
    id: string;
    ip_address?: string | null;
    user_agent?: string | null;
    device: string;
    last_active_at: string;
    is_current_device: boolean;
};

export type DashboardStats = {
    players: number;
    active_players: number;
    courts: number;
    bookings_today: number;
    pending_bookings: number;
    upcoming_tournaments: number;
    matches_scheduled: number;
    bookings_yesterday: number;
    bookings_this_month: number;
    members_new_this_week: number;
    courts_available: number;
};

export type BookingStatusBreakdownPoint = {
    status: string;
    count: number;
};

export type DashboardMatchStats = {
    scheduled: number;
    in_progress: number;
    completed: number;
    cancelled: number;
    total: number;
};

export type RevenueSource = 'bookings' | 'walk_in' | 'pos' | 'rentals' | 'open_play';

export type RevenueBucket = Record<RevenueSource, number> & {
    key: string;
    label: string;
    total: number;
};

export type RevenueSeries = {
    buckets: RevenueBucket[];
    current: Record<RevenueSource, number> & { total: number };
    previous_total: number;
};

export type RevenueGranularity = 'day' | 'week' | 'month';

export type DashboardData = {
    stats: DashboardStats;
    resourceAvailability: Resource[];
    sales: Record<RevenueGranularity, RevenueSeries>;
    bookingStatusBreakdown: BookingStatusBreakdownPoint[];
    recentBookings?: ResourceBooking[];
    openPlaySessions?: OpenPlaySession[];
    announcements?: Announcement[];
};

export type SearchResults = {
    players: Player[];
    courts: Resource[];
    tournaments: Pick<Tournament, 'id' | 'name' | 'slug' | 'starts_at'>[];
    coaches: Coach[];
};
