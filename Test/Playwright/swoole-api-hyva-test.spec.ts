import {test, HYVA_THEME} from './lib/swoole-api';
import {defineSwooleApiTests} from './lib/swoole-api-tests';

test.describe('Swoole API server (Hyva)', function () {
    defineSwooleApiTests(HYVA_THEME);
});
