import { Render } from '../Render/Render.js';

export var PageOrientation = /*#__PURE__*/ function(PageOrientation) {
    PageOrientation[PageOrientation["LEFT"] = 0] = "LEFT";
    PageOrientation[PageOrientation["RIGHT"] = 1] = "RIGHT";
    return PageOrientation;
}({});
export var PageDensity = /*#__PURE__*/ function(PageDensity) {
    PageDensity["SOFT"] = "soft";
    PageDensity["HARD"] = "hard";
    return PageDensity;
}({});
export class Page {
    state;
    render;
    orientation;
    createdDensity;
    nowDrawingDensity;
    constructor(render, density){
        this.state = {
            angle: 0,
            area: [],
            position: {
                x: 0,
                y: 0
            },
            hardAngle: 0,
            hardDrawingAngle: 0
        };
        this.createdDensity = density;
        this.nowDrawingDensity = this.createdDensity;
        this.render = render;
    }
    setDensity(density) {
        this.createdDensity = density;
        this.nowDrawingDensity = density;
    }
    setDrawingDensity(density) {
        this.nowDrawingDensity = density;
    }
    setPosition(pagePos) {
        this.state.position = pagePos;
    }
    setAngle(angle) {
        this.state.angle = angle;
    }
    setArea(area) {
        this.state.area = area;
    }
    setHardDrawingAngle(angle) {
        this.state.hardDrawingAngle = angle;
    }
    setHardAngle(angle) {
        this.state.hardAngle = angle;
        this.state.hardDrawingAngle = angle;
    }
    setOrientation(orientation) {
        this.orientation = orientation;
    }
    getDrawingDensity() {
        return this.nowDrawingDensity;
    }
    getDensity() {
        return this.createdDensity;
    }
    getHardAngle() {
        return this.state.hardAngle;
    }
}
