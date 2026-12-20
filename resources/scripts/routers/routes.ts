import React, { lazy } from 'react';
import ServerConsole from '@/components/server/console/ServerConsoleContainer';
import DatabasesContainer from '@/components/server/databases/DatabasesContainer';
import ScheduleContainer from '@/components/server/schedules/ScheduleContainer';
import UsersContainer from '@/components/server/users/UsersContainer';
import BackupContainer from '@/components/server/backups/BackupContainer';
import NetworkContainer from '@/components/server/network/NetworkContainer';
import StartupContainer from '@/components/server/startup/StartupContainer';
import FileManagerContainer from '@/components/server/files/FileManagerContainer';
import SettingsContainer from '@/components/server/settings/SettingsContainer';
import AccountOverviewContainer from '@/components/dashboard/AccountOverviewContainer';
import AccountApiContainer from '@/components/dashboard/AccountApiContainer';
import AccountSSHContainer from '@/components/dashboard/ssh/AccountSSHContainer';
import ActivityLogContainer from '@/components/dashboard/activity/ActivityLogContainer';
import ServerActivityLogContainer from '@/components/server/ServerActivityLogContainer';
import Translate from '@/components/elements/Translate';

// Each of the router files is already code split out appropriately — so
// all of the items above will only be loaded in when that router is loaded.
//
// These specific lazy loaded routes are to avoid loading in heavy screens
// for the server dashboard when they're only needed for specific instances.
const FileEditContainer = lazy(() => import('@/components/server/files/FileEditContainer'));
const ScheduleEditContainer = lazy(() => import('@/components/server/schedules/ScheduleEditContainer'));

interface RouteDefinition {
    path: string;
    // If undefined is passed this route is still rendered into the router itself
    // but no navigation link is displayed in the sub-navigation menu.
    //
    // Tab names are i18n nodes ("dashboard.tabs.*" namespace keys) so the routers
    // can render them unchanged; the EN text is passed as the fallback child.
    name: React.ReactNode | undefined;
    component: React.ComponentType;
    exact?: boolean;
}

interface ServerRouteDefinition extends RouteDefinition {
    permission: string | string[] | null;
}

interface Routes {
    // All of the routes available under "/account"
    account: RouteDefinition[];
    // All of the routes available under "/server/:id"
    server: ServerRouteDefinition[];
}

// Renders a translated tab name for the sub-navigation. The child is the EN
// fallback, shown until (or if) the "dashboard" namespace is not loaded yet.
const tab = (key: string, fallback: string) =>
    React.createElement(Translate, { ns: 'dashboard', i18nKey: `tabs.${key}` }, fallback);

export default {
    account: [
        {
            path: '/',
            name: tab('account', 'Account'),
            component: AccountOverviewContainer,
            exact: true,
        },
        {
            path: '/api',
            name: tab('api_credentials', 'API Credentials'),
            component: AccountApiContainer,
        },
        {
            path: '/ssh',
            name: tab('ssh_keys', 'SSH Keys'),
            component: AccountSSHContainer,
        },
        {
            path: '/activity',
            name: tab('activity', 'Activity'),
            component: ActivityLogContainer,
        },
    ],
    server: [
        {
            path: '/',
            permission: null,
            name: tab('console', 'Console'),
            component: ServerConsole,
            exact: true,
        },
        {
            path: '/files',
            permission: 'file.*',
            name: tab('files', 'Files'),
            component: FileManagerContainer,
        },
        {
            path: '/files/:action(edit|new)',
            permission: 'file.*',
            name: undefined,
            component: FileEditContainer,
        },
        {
            path: '/databases',
            permission: 'database.*',
            name: tab('databases', 'Databases'),
            component: DatabasesContainer,
        },
        {
            path: '/schedules',
            permission: 'schedule.*',
            name: tab('schedules', 'Schedules'),
            component: ScheduleContainer,
        },
        {
            path: '/schedules/:id',
            permission: 'schedule.*',
            name: undefined,
            component: ScheduleEditContainer,
        },
        {
            path: '/users',
            permission: 'user.*',
            name: tab('users', 'Users'),
            component: UsersContainer,
        },
        {
            path: '/backups',
            permission: 'backup.*',
            name: tab('backups', 'Backups'),
            component: BackupContainer,
        },
        {
            path: '/network',
            permission: 'allocation.*',
            name: tab('network', 'Network'),
            component: NetworkContainer,
        },
        {
            path: '/startup',
            permission: 'startup.*',
            name: tab('startup', 'Startup'),
            component: StartupContainer,
        },
        {
            path: '/settings',
            permission: ['settings.*', 'file.sftp'],
            name: tab('settings', 'Settings'),
            component: SettingsContainer,
        },
        {
            path: '/activity',
            permission: 'activity.*',
            name: tab('activity', 'Activity'),
            component: ServerActivityLogContainer,
        },
    ],
} as Routes;
