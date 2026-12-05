import { UI } from './UI.js';
import { PageFlip } from '../PageFlip.js';

export class HTMLUI extends UI {
    items;
    constructor(inBlock, app, setting, items){
        super(inBlock, app, setting);
        this.wrapper.insertAdjacentHTML('afterbegin', '<div class="stf__block"></div>');
        this.distElement = inBlock.querySelector('.stf__block');
        this.items = items;
        for (const item of items){
            this.distElement.appendChild(item);
        }
        this.setHandlers();
    }
    clear() {
        for (const item of this.items){
            this.parentElement.appendChild(item);
        }
    }
    updateItems(items) {
        this.removeHandlers();
        this.distElement.innerHTML = '';
        for (const item of items){
            this.distElement.appendChild(item);
        }
        this.items = items;
        this.setHandlers();
    }
    update() {
        this.app.getRender().update();
    }
}
