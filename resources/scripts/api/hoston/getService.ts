import http from '@/api/http';
import { HostOnServiceDetail } from '@/api/hoston/types';

export default (uuid: string): Promise<HostOnServiceDetail> => {
    return new Promise((resolve, reject) => {
        http.get(`/api/client/hoston/services/${uuid}`)
            .then(({ data }) => resolve(data))
            .catch(reject);
    });
};
