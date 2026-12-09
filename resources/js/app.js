import './bootstrap';

// Alpine's CSP build reads expressions without eval, so the Content Security Policy needs no
// 'unsafe-eval'. Keep view expressions simple (npm run check:alpine); see components/portal.js.
import Alpine from '@alpinejs/csp';
import './page-actions';
import collapse from '@alpinejs/collapse';
import L from 'leaflet';

import { createEcho } from './echo';
import { registerMapComponents } from './components/maps';
import { registerLiveComponents } from './components/live';
import { registerThemeComponent } from './components/theme';
import { registerPortalComponents } from './components/portal';

window.L = L;
window.Echo = createEcho();

Alpine.plugin(collapse);
registerMapComponents(Alpine);
registerLiveComponents(Alpine);
registerThemeComponent(Alpine);
registerPortalComponents(Alpine);

window.Alpine = Alpine;
Alpine.start();
