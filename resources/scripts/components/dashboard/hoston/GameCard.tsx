import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import tw from 'twin.macro';
import styled from 'styled-components/macro';
import { useTranslation } from 'react-i18next';
import { HostOnService } from '@/api/hoston/types';
import { isProvisioningRunning } from '@/api/hoston/status';
import StatusBadge from '@/components/dashboard/hoston/StatusBadge';
import ProvisioningProgress from '@/components/dashboard/hoston/ProvisioningProgress';

const Card = styled.div<{ $failed: boolean }>`
    ${tw`bg-neutral-800 rounded-lg p-5 border border-neutral-700 transition-colors duration-150`};
    ${(props) => (props.$failed ? tw`border-red-700 bg-red-900/20` : tw`hover:border-cyan-600`)};
`;

const DeleteButton = styled.button`
    ${tw`mt-3 inline-block text-xs text-red-400 hover:text-red-300 no-underline rounded border border-red-800 hover:border-red-500 px-2 py-1 transition-colors duration-150 disabled:opacity-50 disabled:cursor-not-allowed`};
`;

const profileText = (service: HostOnService): string => {
    const parts: string[] = [];
    if (service.profile) {
        parts.push(`${service.profile.cpu} vCPU`, `${Math.round(service.profile.memory / 1024)} GB RAM`, `${service.profile.disk} GB NVMe`);
    }
    if (service.location) {
        parts.push(service.location.short.toUpperCase());
    }

    return parts.join(' · ');
};

interface Props {
    service: HostOnService;
    className?: string;
    /** Wird nach dem Bestätigen aufgerufen — führt den asynchronen Delete aus und revalidiert die Liste. */
    onDelete?: () => Promise<void> | void;
}

/**
 * A standalone game service card (dedicated virtual machine). Active services
 * with a game server link to the server console.
 */
export default ({ service, className, onDelete }: Props) => {
    const { t } = useTranslation('dashboard');
    const [deleting, setDeleting] = useState(false);
    const provisioning = service.provisioning;
    const running = provisioning !== null && isProvisioningRunning(provisioning);
    const server = service.server;
    const linked = server !== null && service.status === 'active';

    // Entfernen nur für einsatzbereite bzw. fehlgeschlagene Services —
    // während der Bereitstellung gibt es noch nichts zu löschen.
    const canDelete = onDelete !== undefined && (service.status === 'active' || service.status === 'failed');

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

    const inner = (
        <>
            <div css={tw`flex items-start justify-between mb-3`}>
                <p css={tw`text-lg font-header font-medium text-neutral-100 break-words mr-3 min-w-0`}>{service.name}</p>
                <div css={tw`flex items-center space-x-2 flex-none`}>
                    {provisioning !== null && running && <StatusBadge status={provisioning.status} />}
                    <StatusBadge status={service.status} />
                </div>
            </div>
            {service.status === 'failed' && provisioning?.error && (
                <p css={tw`text-xs text-red-300 mb-3 break-words`}>{provisioning.error}</p>
            )}
            {provisioning !== null && running && <ProvisioningProgress provisioning={provisioning} />}
            <p css={tw`text-xs text-neutral-500 mt-3`}>{profileText(service)}</p>
            {linked && (
                <p css={tw`text-xs text-cyan-400 mt-2`}>{t('services.open_server')}</p>
            )}
            {canDelete && (
                <DeleteButton
                    onClick={(e) => {
                        // Die Karte selbst ist ein Link — ohne preventDefault
                        // würde der Klick auf den Button zur Server-ansicht navigieren.
                        e.preventDefault();
                        e.stopPropagation();
                        onDeleteClick();
                    }}
                    disabled={deleting}
                >
                    {deleting ? '…' : t('services.delete_game')}
                </DeleteButton>
            )}
        </>
    );

    return linked ? (
        <Card as={Link} to={`/server/${server.identifier}`} $failed={false} className={className}>
            {inner}
        </Card>
    ) : (
        <Card $failed={service.status === 'failed'} className={className}>
            {inner}
        </Card>
    );
};
