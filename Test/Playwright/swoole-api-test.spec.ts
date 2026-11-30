import {test, LUMA_THEME} from './lib/swoole-api';
import {defineSwooleApiTests} from './lib/swoole-api-tests';

test.describe('Swoole API server (Luma)', function () {
    defineSwooleApiTests(LUMA_THEME);
});
