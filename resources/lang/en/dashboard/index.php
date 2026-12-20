<?php

return [
    'search' => 'Search for servers...',
    'no_matches' => 'There were no servers found matching the search criteria provided.',
    'cpu_title' => 'CPU',
    'memory_title' => 'Memory',

    // Games catalogue (GamesContainer).
    'games' => [
        'title' => 'Games',
        'heading' => 'Choose your game',
        'description' => 'Every game server runs on its own isolated, dedicated virtual machine.',
        'coming_soon' => 'Coming soon',
        'order' => 'Order',
        'ordering' => '…',
        'back_to_dashboard' => 'Back to dashboard',
        'badge_cloud' => 'Game Cloud',
        'badge_shared' => 'On your Cloud',
        'profile_cloud' => '{{cpu}} vCPU · {{memory}} GB RAM · {{disk}} GB NVMe — your own VM',
        'profile_shared' => '{{memory}} GB on your Game Cloud',
        'profile_default' => '{{cpu}} vCPU · {{memory}} GB RAM · {{disk}} GB NVMe',
    ],

    // My Services page (hoston/*).
    'services' => [
        'title' => 'My Services',
        'description' => 'Your game clouds and game servers at a glance.',
        'empty' => 'You don\'t have any services yet. <0>Order a game</0> to get started.',
        'game_clouds' => 'Game Clouds',
        'games' => 'Games',
        'order_another' => 'Order another game',
        'open_server' => 'Open server →',
        'vm_status' => 'VM {{status}}',
        'delete_game' => 'Delete game',
        'delete_game_confirm' => 'Remove this game server? The game data will be deleted.',
        'delete_cloud' => 'Delete cloud',
        'delete_cloud_confirm' => 'Terminate the game cloud VM? This cannot be undone.',
        'delete_cloud_blocked' => 'Remove the installed games first',
    ],

    // Dashboard notice above the server list (ProvisioningNotice).
    'notice' => [
        'provisioning_one' => '{{count}} service is being provisioned',
        'provisioning_other' => '{{count}} services are being provisioned',
        'failed_one' => '{{count}} service failed to provision',
        'failed_other' => '{{count}} services failed to provision',
        'view_services' => 'My Services →',
    ],

    // Provisioning step labels (ProvisioningProgress).
    'steps' => [
        'preparing' => 'Preparing provisioning',
        'selecting_host' => 'Selecting host',
        'creating_vm' => 'Creating virtual machine',
        'configuring_vm' => 'Configuring virtual machine',
        'starting_vm' => 'Starting virtual machine',
        'waiting_for_vm' => 'Waiting for virtual machine',
        'bootstrapping' => 'Bootstrapping system',
        'installing_wings' => 'Installing Wings',
        'registering_node' => 'Registering node',
        'configuring_network' => 'Configuring network',
        'creating_allocations' => 'Creating allocations',
        'creating_game_server' => 'Creating game server',
        'installing_game' => 'Installing game',
        'starting_game' => 'Starting game server',
        'verifying' => 'Verifying installation',
    ],

    // Status labels (StatusBadge).
    'status' => [
        'pending' => 'Pending',
        'provisioning' => 'Provisioning',
        'terminating' => 'Terminating',
        'active' => 'Active',
        'running' => 'Running',
        'success' => 'Success',
        'failed' => 'Failed',
        'suspended' => 'Suspended',
        'stopped' => 'Stopped',
        'terminated' => 'Terminated',
        'completed' => 'Completed',
        'rolled_back' => 'Rolled back',
        'waiting_for_bootstrap' => 'Waiting for bootstrap',
        'rolling_back' => 'Rolling back',
    ],

    // Sub-navigation tab labels (routers/routes.ts).
    'tabs' => [
        'account' => 'Account',
        'api_credentials' => 'API Credentials',
        'ssh_keys' => 'SSH Keys',
        'activity' => 'Activity',
        'console' => 'Console',
        'files' => 'Files',
        'databases' => 'Databases',
        'schedules' => 'Schedules',
        'users' => 'Users',
        'backups' => 'Backups',
        'network' => 'Network',
        'startup' => 'Startup',
        'settings' => 'Settings',
    ],

    // Server list (DashboardContainer).
    'servers' => [
        'title' => 'Dashboard',
        'showing_your_servers' => 'Showing your servers',
        'showing_others_servers' => 'Showing others\' servers',
        'empty_own' => 'There are no servers associated with your account.',
        'empty_others' => 'There are no other servers to display.',
    ],

    // Server row states (ServerRow).
    'row' => [
        'suspended' => 'Suspended',
        'connection_error' => 'Connection Error',
        'under_maintenance' => 'Under Maintenance',
        'transferring' => 'Transferring',
        'installing' => 'Installing',
        'restoring_backup' => 'Restoring Backup',
        'unavailable' => 'Unavailable',
        'unlimited' => 'Unlimited',
        'of' => 'of {{limit}}',
    ],

    // Server search (SearchContainer, SearchModal).
    'search_tooltip' => 'Search',
    'search_label' => 'Search term',
    'search_description' => 'Enter a server name, uuid, or allocation to begin searching.',
    'search_validation' => 'Please enter at least three characters to begin searching.',
];
