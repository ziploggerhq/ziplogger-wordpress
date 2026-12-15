// The Agent Detection bundle: the SDK's actor detector, published as one global for the loader in
// agents.js. Kept separate so sites (and visitors) without Agent Detection never download it.
import { attachActorDetector } from '@ziplogger/browser/actor';

try {
  Object.defineProperty(window, '__ziploggerActor', { value: attachActorDetector, configurable: true });
} catch (e) {
  window.__ziploggerActor = attachActorDetector;
}
