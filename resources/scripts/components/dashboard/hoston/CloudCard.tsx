import React from 'react';
import { Link } from 'react-router-dom';
import useSWR from 'swr';
import tw from 'twin.macro';
import styled from 'styled-components/macro';
import { useTranslation } from 'react-i18next';
import { HostOnService, HostOnServiceDetail } from '@/api/hoston/types';
import { formatStatus, isProvisioningRunning } from '@/api/hoston/status';
import getService from '@/api/hoston/getService';
import StatusBadge from '@/components/dashboard/hoston/StatusBadge';
import ProvisioningProgress from '@/components/dashboard/hoston/ProvisioningProgress';

const Card = styled.div<{ $failed: boolean }>`
    ${tw`bg-neutral-800 rounded-lg p-5 border border-neutral-700 transition-colors duration-150`};
    ${(props) => (props.$failed ? tw`border-red-700 bg-red-900/20` : tw`hover:border-cyan-600`)};
`;

/**
 * A row for a game installed onto a game cloud. Active games with a game
 * server link to the server console.
 */
const CloudGameRow = ({ game }: { game: HostOnService }) => {
    const provisioning = game.provisioning;
    const running = provisioning !== null && isProvisioningRunning(provisioning);
    const server = game.server;
    const linked = server !== null && game.status === 'active';

    const row = (
        <div css={tw`flex items-center justify-between bg-neutral-900/60 rounded px-3 py-2`}>
            <div css={tw`min-w-0 mr-3`}>
                <p css={tw`text-sm text-neutral-200 break-words`}>{game.name}</p>
                {game.status === 'failed' && provisioning?.error && (
                    <p css={tw`text-xs text-red-300 mt-1 break-words`}>{provisioning.error}</p>
                )}
                {provisioning !== null && running && (
                    <ProvisioningProgress provisioning={provisioning} css={tw`mt-2`} />
                )}
            </div>
            <div css={tw`flex items-center space-x-2 flex-none`}>
                {provisioning !== null && running && <StatusBadge status={provisioning.status} />}
                <StatusBadge status={game.status} />
            </div>
        </div>
    );

    return linked ? (
        <Link to={`/server/${server.identifier}`} css={tw`block rounded no-underline hover:bg-neutral-800`}>
            {row}
        </Link>
    ) : (
        row
    );
};

interface Props {
    cloud: HostOnService;
    games: HostOnService[];
    className?: string;
}

/**
 * A game cloud card: the cloud itself plus the games installed onto it. Clouds
 * without a linked game server fetch their infrastructure details (public IP,
 * VM status) lazily from the detail endpoint.
 */
export default ({ cloud, games, className }: Props) => {
    const { t } = useTranslation('dashboard');
    const needsInfrastructure = cloud.server === null && cloud.status !== 'terminated';
    const { data: detail } = useSWR<HostOnServiceDetail | undefined>(
        needsInfrastructure ? `hoston-service-${cloud.id}` : null,
        () => getService(cloud.id)
    );

    const provisioning = cloud.provisioning;
    const running = provisioning !== null && isProvisioningRunning(provisioning);
    const failed = cloud.status === 'failed';
    const infrastructure = detail?.infrastructure ?? null;

    const summary = [
        cloud.profile ? `${cloud.profile.cpu} vCPU` : null,
        cloud.profile ? `${Math.round(cloud.profile.memory / 1024)} GB RAM` : null,
        cloud.profile ? `${cloud.profile.disk} GB NVMe` : null,
        cloud.location ? cloud.location.short.toUpperCase() : null,
        infrastructure?.public_ip,
        infrastructure?.vm_status
            ? t('services.vm_status', {
                  status: t(`status.${infrastructure.vm_status}`, { defaultValue: formatStatus(infrastructure.vm_status) }),
              })
            : null,
    ]
        .filter(Boolean)
        .join(' · ');

    return (
        <Card $failed={failed} className={className}>
            <div css={tw`flex items-start justify-between mb-1`}>
                <div css={tw`min-w-0 mr-3`}>
                    <p css={tw`text-lg font-header font-medium text-neutral-100 break-words`}>{cloud.name}</p>
                    <p css={tw`text-xs text-cyan-300`}>{t('games.badge_cloud')}</p>
                </div>
                <div css={tw`flex items-center space-x-2 flex-none`}>
                    {provisioning !== null && running && <StatusBadge status={provisioning.status} />}
                    <StatusBadge status={cloud.status} />
                </div>
            </div>
            {failed && provisioning?.error && (
                <p css={tw`text-xs text-red-300 mt-1 break-words`}>{provisioning.error}</p>
            )}
            {provisioning !== null && running && <ProvisioningProgress provisioning={provisioning} css={tw`mt-2`} />}
            <p css={tw`text-xs text-neutral-500 mt-2`}>{summary}</p>
            {cloud.server !== null && cloud.status === 'active' && (
                <Link to={`/server/${cloud.server.identifier}`} css={tw`inline-block text-xs text-cyan-400 mt-2 no-underline`}>
                    {t('services.open_server')}
                </Link>
            )}
            {games.length > 0 && (
                <div css={tw`mt-4 border-t border-neutral-700 pt-3 space-y-2`}>
                    {games.map((game) => (
                        <CloudGameRow key={game.id} game={game} />
                    ))}
                </div>
            )}
        </Card>
    );
};
