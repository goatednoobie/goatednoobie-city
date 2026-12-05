import { PageFlip } from '../PageFlip.js';
export class EventObject {
    events = new Map();
    on(eventName, callback) {
        if (!this.events.has(eventName)) {
            this.events.set(eventName, [
                callback
            ]);
        } else {
            this.events.get(eventName).push(callback);
        }
        return this;
    }
    off(event) {
        this.events.delete(event);
    }
    trigger(eventName, app, data = null) {
        if (!this.events.has(eventName)) return;
        for (const callback of this.events.get(eventName)){
            callback({
                data,
                object: app
            });
        }
    }
}
