import React from 'react';
import tw from 'twin.macro';
import { useTranslation } from 'react-i18next';
import { HostOnProvisioning } from '@/api/hoston/types';
import { formatStep, stepProgress } from '@/api/hoston/status';

/**
 * Compact provisioning progress: a thin progress bar plus the "done/total ·
 * current step" line, e.g. "5/14 · Creating game server".
 */
export default ({ provisioning, className }: { provisioning: HostOnProvisioning; className?: string }) => {
    const { t } = useTranslation('dashboard');
    const { done, total } = stepProgress(provisioning);
    const percent = total > 0 ? Math.round((done / total) * 100) : 0;
    const step = provisioning.current_step;

    return (
        <div className={className} css={tw`text-xs text-neutral-400`}>
            <div css={tw`h-1 rounded bg-neutral-700 mb-2`}>
                <div
                    css={tw`h-1 rounded bg-cyan-500 transition-all duration-500`}
                    style={{ width: `${percent}%` }}
                />
            </div>
            <p>
                {total > 0 ? `${done}/${total}` : '…'} ·{' '}
                {step ? t(`steps.${step}`, { defaultValue: formatStep(step) }) : t('steps.preparing')}
            </p>
        </div>
    );
};
