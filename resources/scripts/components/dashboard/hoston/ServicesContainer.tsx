import React, { useEffect } from 'react';
import useSWR from 'swr';
import { Link } from 'react-router-dom';
import tw from 'twin.macro';
import styled, { keyframes } from 'styled-components/macro';
import { useTranslation } from 'react-i18next';
import PageContentBlock from '@/components/elements/PageContentBlock';
import Translate from '@/components/elements/Translate';
import { HostOnService } from '@/api/hoston/types';
import getServices from '@/api/hoston/getServices';
import deleteService from '@/api/hoston/deleteService';
import { isProvisioningActive } from '@/api/hoston/status';
import useFlash from '@/plugins/useFlash';
import CloudCard from '@/components/dashboard/hoston/CloudCard';
import GameCard from '@/components/dashboard/hoston/GameCard';

const pulse = keyframes`
    0%, 100% {
        opacity: 1;
    }
    50% {
        opacity: 0.35;
    }
`;

const SkeletonCard = styled.div`
    ${tw`bg-neutral-800 rounded-lg p-5 border border-neutral-700`};
`;

const SkeletonLine = styled.div<{ $width: string; $height: string }>`
    ${tw`rounded bg-neutral-700/70 mb-4`};
    width: ${(props) => props.$width};
    height: ${(props) => props.$height};
    animation: ${pulse} 1.8s ease-in-out infinite;
`;

const SkeletonServiceCards = () => (
    <div css={tw`grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6`}>
        {[0, 1, 2].map((index) => (
            <SkeletonCard key={index}>
                <div css={tw`flex items-start justify-between mb-4`}>
                    <SkeletonLine $width={'50%'} $height={'1.25rem'} css={tw`mb-0`} />
                    <SkeletonLine $width={'4.5rem'} $height={'1.25rem'} css={tw`mb-0`} />
                </div>
                <SkeletonLine $width={'100%'} $height={'0.75rem'} />
                <SkeletonLine $width={'85%'} $height={'0.75rem'} css={tw`mb-8`} />
                <SkeletonLine $width={'40%'} $height={'0.75rem'} css={tw`mb-0`} />
            </SkeletonCard>
        ))}
    </div>
);

/**
 * The "My Services" page: game clouds (with the games installed onto them) and
 * standalone game servers, including live provisioning progress.
 */
export default () => {
    const { t } = useTranslation('dashboard');
    const { clearFlashes, clearAndAddHttpError } = useFlash();

    const { data: services, error, revalidate } = useSWR<HostOnService[]>('/api/client/hoston/services', getServices);

    // Poll quickly while anything is being provisioned, otherwise back off to
    // a slow interval. SWR's own refreshInterval cannot depend on the fetched
    // data with the current SWR version, so revalidation is driven manually.
    const activeProvisioning = isProvisioningActive(services);
    useEffect(() => {
        const interval = setInterval(() => {
            if (activeProvisioning) {
                revalidate();
            }
        }, activeProvisioning ? 5000 : 30000);

        return () => clearInterval(interval);
    }, [activeProvisioning, revalidate]);

    useEffect(() => {
        if (error) clearAndAddHttpError({ key: 'services', error });
        if (!error) clearFlashes('services');
    }, [error]);

    // Zentraler Delete-Handler: dispatcht den asynchronen Terminate-Job,
    // revalidiert die Services-Liste und flasht Fehler in den "services"-Key.
    // Nur der Delete wird angeboten — Suspend/Unsuspend ist ein Billing-
    // Feature und gehört bewusst nicht in den Kunden-Selbstservice.
    const handleDelete = async (uuid: string) => {
        try {
            await deleteService(uuid);
            await revalidate();
        } catch (deleteError) {
            clearAndAddHttpError({ key: 'services', error: deleteError });
        }
    };

    if (!services) {
        return (
            <PageContentBlock title={t('services.title')} showFlashKey={'services'}>
                <div css={tw`mb-8`}>
                    <SkeletonLine $width={'40%'} $height={'2rem'} css={tw`mb-4`} />
                    <SkeletonLine $width={'55%'} $height={'1rem'} css={tw`mb-0`} />
                </div>
                <SkeletonServiceCards />
            </PageContentBlock>
        );
    }

    const clouds = services.filter((service) => service.profile?.infrastructure_type === 'cloud');
    // Games installed onto a cloud share the cloud's compute instance.
    const cloudGames = services.filter(
        (service) =>
            service.profile?.infrastructure_type !== 'cloud' &&
            service.compute_instance_id !== null &&
            clouds.some((cloud) => cloud.compute_instance_id === service.compute_instance_id)
    );
    const games = services.filter(
        (service) => service.profile?.infrastructure_type !== 'cloud' && !cloudGames.includes(service)
    );

    return (
        <PageContentBlock title={t('services.title')} showFlashKey={'services'}>
            <div css={tw`mb-8`}>
                <h1 css={tw`text-3xl font-header font-medium text-neutral-100`}>{t('services.title')}</h1>
                <p css={tw`text-neutral-400 mt-1`}>{t('services.description')}</p>
            </div>
            {services.length === 0 && (
                <p css={tw`text-center text-sm text-neutral-400`}>
                    <Translate
                        ns={'dashboard'}
                        i18nKey={'services.empty'}
                        components={[
                            <Link to={'/games'} css={tw`text-cyan-400 hover:text-cyan-300 no-underline`} />,
                        ]}
                    />
                </p>
            )}
            {clouds.length > 0 && (
                <div css={tw`mb-10`}>
                    <h2 css={tw`text-xl font-header font-medium text-neutral-200 mb-4`}>{t('services.game_clouds')}</h2>
                    <div css={tw`grid grid-cols-1 md:grid-cols-2 gap-6`}>
                        {clouds.map((cloud) => (
                            <CloudCard
                                key={cloud.id}
                                cloud={cloud}
                                games={cloudGames.filter((game) => game.compute_instance_id === cloud.compute_instance_id)}
                                onDeleteService={handleDelete}
                            />
                        ))}
                    </div>
                </div>
            )}
            {games.length > 0 && (
                <div css={tw`mb-10`}>
                    <h2 css={tw`text-xl font-header font-medium text-neutral-200 mb-4`}>{t('services.games')}</h2>
                    <div css={tw`grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6`}>
                        {games.map((service) => (
                            <GameCard key={service.id} service={service} onDelete={() => handleDelete(service.id)} />
                        ))}
                    </div>
                </div>
            )}
            <div css={tw`text-center`}>
                <Link to={'/games'} css={tw`text-neutral-500 hover:text-neutral-300 text-sm no-underline`}>
                    {t('services.order_another')}
                </Link>
            </div>
        </PageContentBlock>
    );
};
