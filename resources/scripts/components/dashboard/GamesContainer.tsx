import React, { useState } from 'react';
import useSWR from 'swr';
import { Link, useHistory } from 'react-router-dom';
import tw from 'twin.macro';
import styled, { keyframes } from 'styled-components/macro';
import { useTranslation } from 'react-i18next';
import PageContentBlock from '@/components/elements/PageContentBlock';
import http from '@/api/http';
import useFlash from '@/plugins/useFlash';

interface CatalogProfile {
    name: string;
    slug: string;
    cpu: number;
    memory: number;
    disk: number;
    game_memory: number;
    infrastructure_type: string;
    price: string | null;
}

interface CatalogEntry {
    id: string;
    name: string;
    slug: string;
    description: string | null;
    artwork: string | null;
    profiles: CatalogProfile[];
}

const Card = styled.div`
    ${tw`bg-neutral-800 rounded-lg p-6 border border-neutral-700 transition-colors duration-150 hover:border-cyan-600`};
`;

const GameTitle = styled.h2`
    ${tw`text-xl font-header font-medium text-neutral-100 mb-1`};
`;

const pulse = keyframes`
    0%, 100% {
        opacity: 1;
    }
    50% {
        opacity: 0.35;
    }
`;

const SkeletonCard = styled.div`
    ${tw`bg-neutral-800 rounded-lg p-6 border border-neutral-700`};
`;

const SkeletonLine = styled.div<{ $width: string; $height: string }>`
    ${tw`rounded bg-neutral-700/70 mb-4`};
    width: ${(props) => props.$width};
    height: ${(props) => props.$height};
    animation: ${pulse} 1.8s ease-in-out infinite;
`;

const SkeletonGameCards = () => (
    <div css={tw`grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6`}>
        {[0, 1, 2].map((index) => (
            <SkeletonCard key={index}>
                <SkeletonLine $width={'55%'} $height={'1.5rem'} css={tw`mb-6`} />
                <SkeletonLine $width={'100%'} $height={'0.75rem'} />
                <SkeletonLine $width={'90%'} $height={'0.75rem'} />
                <SkeletonLine $width={'70%'} $height={'0.75rem'} css={tw`mb-8`} />
                <div css={tw`flex items-center justify-between`}>
                    <SkeletonLine $width={'45%'} $height={'0.75rem'} css={tw`mb-0`} />
                    <SkeletonLine $width={'5rem'} $height={'2.25rem'} css={tw`mb-0`} />
                </div>
            </SkeletonCard>
        ))}
    </div>
);

export default () => {
    const { t } = useTranslation('dashboard');
    const { clearAndAddHttpError } = useFlash();
    const [ordering, setOrdering] = useState<string | null>(null);
    const history = useHistory();

    const { data, error } = useSWR<CatalogEntry[]>('/api/client/hoston/catalog', async () => {
        const response = await http.get('/api/client/hoston/catalog');

        return response.data;
    });

    if (error) {
        clearAndAddHttpError({ key: 'games', error });
    }

    const order = (slug: string) => {
        setOrdering(slug);
        http.post('/api/client/hoston/order', { product: slug })
            .then(() => {
                // Send the customer to their services overview, where the
                // provisioning progress of the new order is visible.
                history.push('/services');
            })
            .catch((err) => {
                clearAndAddHttpError({ key: 'games', error: err });
                setOrdering(null);
            });
    };

    if (!data) {
        return (
            <PageContentBlock title={t('games.title')} showFlashKey={'games'}>
                <div css={tw`mb-8`}>
                    <SkeletonLine $width={'40%'} $height={'2rem'} css={tw`mb-4`} />
                    <SkeletonLine $width={'55%'} $height={'1rem'} css={tw`mb-0`} />
                </div>
                <SkeletonGameCards />
            </PageContentBlock>
        );
    }

    return (
        <PageContentBlock title={t('games.title')} showFlashKey={'games'}>
            <div css={tw`mb-8`}>
                <h1 css={tw`text-3xl font-header font-medium text-neutral-100`}>{t('games.heading')}</h1>
                <p css={tw`text-neutral-400 mt-1`}>{t('games.description')}</p>
            </div>
            <div css={tw`grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6`}>
                {data.map((entry) => (
                    <Card key={entry.slug}>
                        <GameTitle>{entry.name}</GameTitle>
                        <p css={tw`text-neutral-400 text-sm mb-4`}>{entry.description ?? ''}</p>
                        {entry.profiles.length === 0 ? (
                            <p css={tw`text-neutral-500 text-sm italic`}>{t('games.coming_soon')}</p>
                        ) : (
                            <div css={tw`space-y-3`}>
                                {entry.profiles.map((profile) => (
                                    <div key={profile.slug} css={tw`flex items-center justify-between`}>
                                        <div>
                                            <p css={tw`text-neutral-200 font-medium`}>
                                                {profile.name}
                                                {profile.infrastructure_type === 'cloud' && (
                                                    <span css={tw`ml-2 px-2 py-0.5 rounded bg-cyan-600/20 text-cyan-300 text-xs`}>
                                                        {t('games.badge_cloud')}
                                                    </span>
                                                )}
                                                {profile.infrastructure_type === 'shared' && (
                                                    <span css={tw`ml-2 px-2 py-0.5 rounded bg-purple-600/20 text-purple-300 text-xs`}>
                                                        {t('games.badge_shared')}
                                                    </span>
                                                )}
                                            </p>
                                            <p css={tw`text-neutral-500 text-xs`}>
                                                {profile.infrastructure_type === 'cloud'
                                                    ? t('games.profile_cloud', {
                                                          cpu: profile.cpu,
                                                          memory: Math.round(profile.memory / 1024),
                                                          disk: profile.disk,
                                                      })
                                                    : profile.infrastructure_type === 'shared'
                                                      ? t('games.profile_shared', {
                                                            memory: Math.round(profile.game_memory / 1024),
                                                        })
                                                      : t('games.profile_default', {
                                                            cpu: profile.cpu,
                                                            memory: Math.round(profile.memory / 1024),
                                                            disk: profile.disk,
                                                        })}
                                            </p>
                                        </div>
                                        {/* While any order request is in flight every button is
                                            disabled, so a second click can never double-submit. */}
                                        <button
                                            disabled={ordering !== null}
                                            onClick={() => order(profile.slug)}
                                            css={tw`px-4 py-2 rounded bg-cyan-600 hover:bg-cyan-500 text-white text-sm font-medium transition-colors duration-150 disabled:opacity-50`}
                                        >
                                            {ordering === profile.slug ? t('games.ordering') : t('games.order')}
                                        </button>
                                    </div>
                                ))}
                            </div>
                        )}
                    </Card>
                ))}
            </div>
            <div css={tw`mt-8 text-center`}>
                <Link to={'/'} css={tw`text-neutral-500 hover:text-neutral-300 text-sm no-underline`}>
                    {t('games.back_to_dashboard')}
                </Link>
            </div>
        </PageContentBlock>
    );
};
