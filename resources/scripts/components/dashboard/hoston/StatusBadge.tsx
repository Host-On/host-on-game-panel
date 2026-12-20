import React from 'react';
import tw, { TwStyle } from 'twin.macro';
import styled from 'styled-components/macro';
import { useTranslation } from 'react-i18next';
import { formatStatus } from '@/api/hoston/status';

const colorFor = (status: string): TwStyle => {
    switch (status) {
        case 'active':
        case 'running':
        case 'success':
            return tw`bg-green-600/20 text-green-300`;
        case 'failed':
            return tw`bg-red-600/20 text-red-300`;
        case 'suspended':
        case 'stopped':
            return tw`bg-yellow-600/20 text-yellow-300`;
        case 'terminated':
            return tw`bg-neutral-600/20 text-neutral-400`;
        default:
            return tw`bg-cyan-600/20 text-cyan-300`;
    }
};

const Badge = styled.span<{ $status: string }>`
    ${tw`inline-block px-2 py-0.5 rounded text-xs whitespace-nowrap`};
    ${(props) => colorFor(props.$status)};
`;

/**
 * A colored status badge; unknown statuses render as the default cyan style and
 * fall back to their capitalized machine name for the label.
 */
export default ({ status, className }: { status: string; className?: string }) => {
    const { t } = useTranslation('dashboard');

    return (
        <Badge $status={status} className={className}>
            {t(`status.${status}`, { defaultValue: formatStatus(status) })}
        </Badge>
    );
};
