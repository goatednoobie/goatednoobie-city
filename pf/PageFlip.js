/*! StPageFlip v2.0.7 (https://github.com/Nodlik/StPageFlip)
 * MIT License, Copyright (c) 2020 Nodlik. Converted from TypeScript source for this page.
 */
import { PageCollection } from './Collection/PageCollection.js';
import { ImagePageCollection } from './Collection/ImagePageCollection.js';
import { HTMLPageCollection } from './Collection/HTMLPageCollection.js';

import { Flip, FlipCorner, FlippingState } from './Flip/Flip.js';
import { Orientation, Render } from './Render/Render.js';
import { CanvasRender } from './Render/CanvasRender.js';
import { HTMLUI } from './UI/HTMLUI.js';
import { CanvasUI } from './UI/CanvasUI.js';
import { Helper } from './Helper.js';
import { Page } from './Page/Page.js';
import { EventObject } from './Event/EventObject.js';
import { HTMLRender } from './Render/HTMLRender.js';
import { Settings } from './Settings.js';
import { UI } from './UI/UI.js';

export class PageFlip extends EventObject {
    mousePosition;
    isUserTouch = false;
    isUserMove = false;
    setting = null;
    block;
    pages = null;
    flipController;
    render;
    ui;
    constructor(inBlock, setting){
        super();
        this.setting = new Settings().getSettings(setting);
        this.block = inBlock;
    }
    destroy() {
        this.ui.destroy();
        this.block.remove();
    }
    update() {
        this.render.update();
        this.pages.show();
    }
    loadFromImages(imagesHref) {
        this.ui = new CanvasUI(this.block, this, this.setting);
        const canvas = this.ui.getCanvas();
        this.render = new CanvasRender(this, this.setting, canvas);
        this.flipController = new Flip(this.render, this);
        this.pages = new ImagePageCollection(this, this.render, imagesHref);
        this.pages.load();
        this.render.start();
        this.pages.show(this.setting.startPage);
        setTimeout(()=>{
            this.ui.update();
            this.trigger('init', this, {
                page: this.setting.startPage,
                mode: this.render.getOrientation()
            });
        }, 1);
    }
    loadFromHTML(items) {
        this.ui = new HTMLUI(this.block, this, this.setting, items);
        this.render = new HTMLRender(this, this.setting, this.ui.getDistElement());
        this.flipController = new Flip(this.render, this);
        this.pages = new HTMLPageCollection(this, this.render, this.ui.getDistElement(), items);
        this.pages.load();
        this.render.start();
        this.pages.show(this.setting.startPage);
        setTimeout(()=>{
            this.ui.update();
            this.trigger('init', this, {
                page: this.setting.startPage,
                mode: this.render.getOrientation()
            });
        }, 1);
    }
    updateFromImages(imagesHref) {
        const current = this.pages.getCurrentPageIndex();
        this.pages.destroy();
        this.pages = new ImagePageCollection(this, this.render, imagesHref);
        this.pages.load();
        this.pages.show(current);
        this.trigger('update', this, {
            page: current,
            mode: this.render.getOrientation()
        });
    }
    updateFromHtml(items) {
        const current = this.pages.getCurrentPageIndex();
        this.pages.destroy();
        this.pages = new HTMLPageCollection(this, this.render, this.ui.getDistElement(), items);
        this.pages.load();
        this.ui.updateItems(items);
        this.render.reload();
        this.pages.show(current);
        this.trigger('update', this, {
            page: current,
            mode: this.render.getOrientation()
        });
    }
    clear() {
        this.pages.destroy();
        this.ui.clear();
    }
    turnToPrevPage() {
        this.pages.showPrev();
    }
    turnToNextPage() {
        this.pages.showNext();
    }
    turnToPage(page) {
        this.pages.show(page);
    }
    flipNext(corner = FlipCorner.TOP) {
        this.flipController.flipNext(corner);
    }
    flipPrev(corner = FlipCorner.TOP) {
        this.flipController.flipPrev(corner);
    }
    flip(page, corner = FlipCorner.TOP) {
        this.flipController.flipToPage(page, corner);
    }
    updateState(newState) {
        this.trigger('changeState', this, newState);
    }
    updatePageIndex(newPage) {
        this.trigger('flip', this, newPage);
    }
    updateOrientation(newOrientation) {
        this.ui.setOrientationStyle(newOrientation);
        this.update();
        this.trigger('changeOrientation', this, newOrientation);
    }
    getPageCount() {
        return this.pages.getPageCount();
    }
    getCurrentPageIndex() {
        return this.pages.getCurrentPageIndex();
    }
    getPage(pageIndex) {
        return this.pages.getPage(pageIndex);
    }
    getRender() {
        return this.render;
    }
    getFlipController() {
        return this.flipController;
    }
    getOrientation() {
        return this.render.getOrientation();
    }
    getBoundsRect() {
        return this.render.getRect();
    }
    getSettings() {
        return this.setting;
    }
    getUI() {
        return this.ui;
    }
    getState() {
        return this.flipController.getState();
    }
    getPageCollection() {
        return this.pages;
    }
    startUserTouch(pos) {
        this.mousePosition = pos;
        this.isUserTouch = true;
        this.isUserMove = false;
    }
    userMove(pos, isTouch) {
        if (!this.isUserTouch && !isTouch && this.setting.showPageCorners) {
            this.flipController.showCorner(pos);
        } else if (this.isUserTouch) {
            if (Helper.GetDistanceBetweenTwoPoint(this.mousePosition, pos) > 5) {
                this.isUserMove = true;
                this.flipController.fold(pos);
            }
        }
    }
    userStop(pos, isSwipe = false) {
        if (this.isUserTouch) {
            this.isUserTouch = false;
            if (!isSwipe) {
                if (!this.isUserMove) this.flipController.flip(pos);
                else this.flipController.stopMove();
            }
        }
    }
}
