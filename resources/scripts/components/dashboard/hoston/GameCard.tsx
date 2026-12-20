import React from 'react';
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

/**
 * A standalone game service card (dedicated virtual machine). Active services
 * with a game server link to the server console.
 */
export default ({ service, className }: { service: HostOnService; className?: string }) => {
    const { t } = useTranslation('dashboard');
    const provisioning = service.provisioning;
    const running = provisioning !== null && isProvisioningRunning(provisioning);
    const server = service.server;
    const linked = server !== null && service.status === 'active';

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
