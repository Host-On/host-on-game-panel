import React, { useEffect } from 'react';
import useSWR from 'swr';
import { Link } from 'react-router-dom';
import tw from 'twin.macro';
import PageContentBlock from '@/components/elements/PageContentBlock';
import Spinner from '@/components/elements/Spinner';
import useFlash from '@/plugins/useFlash';
import { HostOnService } from '@/api/hoston/types';
import getServices from '@/api/hoston/getServices';
import { isProvisioningActive } from '@/api/hoston/status';
import CloudCard from '@/components/dashboard/hoston/CloudCard';
import GameCard from '@/components/dashboard/hoston/GameCard';

/**
 * The "My Services" page: game clouds (with the games installed onto them) and
 * standalone game servers, including live provisioning progress.
 */
export default () => {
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

    if (!services) {
        return <Spinner centered />;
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
        <PageContentBlock title={'My Services'} showFlashKey={'services'}>
            <div css={tw`mb-8`}>
                <h1 css={tw`text-3xl font-header font-medium text-neutral-100`}>My Services</h1>
                <p css={tw`text-neutral-400 mt-1`}>Your game clouds and game servers at a glance.</p>
            </div>
            {services.length === 0 && (
                <p css={tw`text-center text-sm text-neutral-400`}>
                    You don&apos;t have any services yet.{' '}
                    <Link to={'/games'} css={tw`text-cyan-400 hover:text-cyan-300 no-underline`}>
                        Order a game
                    </Link>{' '}
                    to get started.
                </p>
            )}
            {clouds.length > 0 && (
                <div css={tw`mb-10`}>
                    <h2 css={tw`text-xl font-header font-medium text-neutral-200 mb-4`}>Game Clouds</h2>
                    <div css={tw`grid grid-cols-1 md:grid-cols-2 gap-6`}>
                        {clouds.map((cloud) => (
                            <CloudCard
                                key={cloud.id}
                                cloud={cloud}
                                games={cloudGames.filter((game) => game.compute_instance_id === cloud.compute_instance_id)}
                            />
                        ))}
                    </div>
                </div>
            )}
            {games.length > 0 && (
                <div css={tw`mb-10`}>
                    <h2 css={tw`text-xl font-header font-medium text-neutral-200 mb-4`}>Games</h2>
                    <div css={tw`grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6`}>
                        {games.map((service) => (
                            <GameCard key={service.id} service={service} />
                        ))}
                    </div>
                </div>
            )}
            <div css={tw`text-center`}>
                <Link to={'/games'} css={tw`text-neutral-500 hover:text-neutral-300 text-sm no-underline`}>
                    Order another game
                </Link>
            </div>
        </PageContentBlock>
    );
};
