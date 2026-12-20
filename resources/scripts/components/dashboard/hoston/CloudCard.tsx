import React, { useState } from 'react';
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

const DeleteButton = styled.button<{ $blocked?: boolean }>`
    ${tw`text-xs text-red-400 hover:text-red-300 no-underline rounded border border-red-800 hover:border-red-500 px-2 py-1 transition-colors duration-150 disabled:opacity-50 disabled:cursor-not-allowed disabled:hover:text-red-400 disabled:hover:border-red-800`};
    ${(props) => (props.$blocked ? tw`opacity-50 cursor-not-allowed` : undefined)};
`;

interface Props {
    cloud: HostOnService;
    games: HostOnService[];
    className?: string;
    /**
     * Führt den asynchronen Delete für eine Service-UUID aus und revalidiert
     * die Services-Liste (Fehler werden zentral in ServicesContainer geflasht).
     */
    onDeleteService?: (uuid: string) => Promise<void> | void;
}

/**
 * A row for a game installed onto a game cloud. Active games with a game
 * server link to the server console. Shared games can be removed individually
 * — only the game server is deleted, the cloud VM stays untouched.
 */
const CloudGameRow = ({ game, onDelete }: { game: HostOnService; onDelete?: () => Promise<void> | void }) => {
    const { t } = useTranslation('dashboard');
    const [deleting, setDeleting] = useState(false);
    const provisioning = game.provisioning;
    const running = provisioning !== null && isProvisioningRunning(provisioning);
    const server = game.server;
    const linked = server !== null && game.status === 'active';

    const canDelete = onDelete !== undefined && (game.status === 'active' || game.status === 'failed');

    const onDeleteClick = async () => {
        if (!onDelete || deleting) {
            return;
        }

        if (!window.confirm(t('services.delete_game_confirm'))) {
            return;
        }

        setDeleting(true);
        try {
            await onDelete();
        } finally {
            setDeleting(false);
        }
    };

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
                {canDelete && (
                    <DeleteButton
                        onClick={(e) => {
                            // Die Zeile ist teilweise ein Link — Klick auf den
                            // Button darf nicht zur Server-ansicht navigieren.
                            e.preventDefault();
                            e.stopPropagation();
                            onDeleteClick();
                        }}
                        disabled={deleting}
                    >
                        {deleting ? '…' : t('services.delete_game')}
                    </DeleteButton>
                )}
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

/**
 * A game cloud card: the cloud itself plus the games installed onto it. Clouds
 * without a linked game server fetch their infrastructure details (public IP,
 * VM status) lazily from the detail endpoint.
 *
 * Note: there are deliberately NO suspend/unsuspend buttons here (or anywhere
 * on the services page) — suspension is a billing feature, not a customer
 * self-service action.
 */
export default ({ cloud, games, className, onDeleteService }: Props) => {
    const { t } = useTranslation('dashboard');
    const [deleting, setDeleting] = useState(false);
    const needsInfrastructure = cloud.server === null && cloud.status !== 'terminated';
    const { data: detail } = useSWR<HostOnServiceDetail | undefined>(
        needsInfrastructure ? `hoston-service-${cloud.id}` : null,
        () => getService(cloud.id)
    );

    const provisioning = cloud.provisioning;
    const running = provisioning !== null && isProvisioningRunning(provisioning);
    const failed = cloud.status === 'failed';
    const infrastructure = detail?.infrastructure ?? null;

    // Die Cloud darf nur entfernt werden, solange keine (nicht terminierten)
    // Spiele mehr auf ihr laufen — sonst blockiert der Lifecycle den Delete
    // und der Kunde würde nur einen Fehler sehen.
    const gamesOnCloud = games.filter((game) => game.status !== 'terminated');
    const cloudBlocked = gamesOnCloud.length > 0;
    const canDeleteCloud =
        onDeleteService !== undefined &&
        !cloudBlocked &&
        (cloud.status === 'active' || cloud.status === 'failed');

    const onDeleteCloudClick = async () => {
        if (!onDeleteService || deleting) {
            return;
        }

        if (!window.confirm(t('services.delete_cloud_confirm'))) {
            return;
        }

        setDeleting(true);
        try {
            await onDeleteService(cloud.id);
        } finally {
            setDeleting(false);
        }
    };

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
            {(canDeleteCloud || (onDeleteService !== undefined && cloudBlocked)) && (
                <div css={tw`mt-3`}>
                    <DeleteButton
                        $blocked={cloudBlocked}
                        onClick={(e) => {
                            e.preventDefault();
                            e.stopPropagation();
                            onDeleteCloudClick();
                        }}
                        disabled={deleting || cloudBlocked}
                        title={cloudBlocked ? t('services.delete_cloud_blocked') : t('services.delete_cloud_confirm')}
                    >
                        {deleting ? '…' : t('services.delete_cloud')}
                    </DeleteButton>
                </div>
            )}
            {games.length > 0 && (
                <div css={tw`mt-4 border-t border-neutral-700 pt-3 space-y-2`}>
                    {games.map((game) => (
                        <CloudGameRow
                            key={game.id}
                            game={game}
                            onDelete={onDeleteService !== undefined ? () => onDeleteService(game.id) : undefined}
                        />
                    ))}
                </div>
            )}
        </Card>
    );
};
