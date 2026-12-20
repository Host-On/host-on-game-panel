import http from '@/api/http';
import { HostOnService } from '@/api/hoston/types';

export default (): Promise<HostOnService[]> => {
    return new Promise((resolve, reject) => {
        http.get('/api/client/hoston/services')
            .then(({ data }) => resolve(data.data || []))
            .catch(reject);
    });
};
