import http from '@/api/http';

// POST /api/client/hoston/services/{uuid}/delete — dispatches the asynchronous
// termination job (HTTP 202). For a shared game only the game server is
// removed; a game cloud is only removed once it has no installed games left.
// The outcome shows up in the service status (revalidate the services list).
export default (uuid: string): Promise<void> => {
    return new Promise((resolve, reject) => {
        http.post(`/api/client/hoston/services/${uuid}/delete`)
            .then(() => resolve())
            .catch(reject);
    });
};
