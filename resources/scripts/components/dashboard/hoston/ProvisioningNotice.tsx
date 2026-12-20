import React from 'react';
import useSWR from 'swr';
import { Link } from 'react-router-dom';
import tw from 'twin.macro';
import { HostOnService } from '@/api/hoston/types';
import getServices from '@/api/hoston/getServices';
import { ACTIVE_JOB_STATUSES, ACTIVE_PROVISIONING_STATUSES } from '@/api/hoston/status';

/**
 * A small notice shown above the server list on the dashboard when there are
 * game services that are currently being provisioned or failed to provision.
 * Links to the "My Services" page for details.
 */
export default () => {
    const { data: services } = useSWR<HostOnService[]>('/api/client/hoston/services', getServices, {
        refreshInterval: 15000,
    });

    if (!services) {
        return null;
    }

    const provisioning = services.filter(
        (service) =>
            ACTIVE_PROVISIONING_STATUSES.includes(service.status) ||
            (service.provisioning !== null && ACTIVE_JOB_STATUSES.includes(service.provisioning.status))
    );
    const failed = services.filter((service) => service.status === 'failed');

    if (provisioning.length === 0 && failed.length === 0) {
        return null;
    }

    const parts = [
        provisioning.length > 0
            ? `${provisioning.length} ${provisioning.length === 1 ? 'service is' : 'services are'} being provisioned`
            : null,
        failed.length > 0
            ? `${failed.length} ${failed.length === 1 ? 'service' : 'services'} failed to provision`
            : null,
    ].filter(Boolean);

    return (
        <div css={tw`mb-4 flex items-center justify-between bg-neutral-800 border border-neutral-700 rounded-lg px-4 py-3`}>
            <p css={tw`text-sm text-neutral-300 mr-4`}>{parts.join(' · ')}.</p>
            <Link to={'/services'} css={tw`text-sm text-cyan-400 hover:text-cyan-300 no-underline whitespace-nowrap`}>
                My Services →
            </Link>
        </div>
    );
};
