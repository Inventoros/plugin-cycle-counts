// Runtime UI bundle of the Basic Cycle Counts plugin.
//
// Inventoros imports dist/plugin.js while the plugin is active and calls this
// default export with an SDK scoped to the plugin (see the core guide,
// docs/PLUGIN_DEVELOPMENT.md, "The runtime bundle").
import './styles.css';
import Queue from './pages/Queue.vue';
import Create from './pages/Create.vue';
import Review from './pages/Review.vue';
import Count from './pages/Count.vue';
import Sheet from './pages/Sheet.vue';
import History from './pages/History.vue';
import Settings from './pages/Settings.vue';
import { installMessages } from './i18n.js';

export default function setup(plugin) {
    installMessages(plugin);

    // The pages register_page() names in CycleCountsPlugin.php.
    plugin.registerPage('Queue', Queue);
    plugin.registerPage('Create', Create);
    plugin.registerPage('Review', Review);
    plugin.registerPage('Count', Count);
    plugin.registerPage('Sheet', Sheet);
    plugin.registerPage('History', History);
    plugin.registerPage('Settings', Settings);
}
