import {registerRoot,Composition} from 'remotion';
import {Pilot} from './Pilot';
const Root=()=> <Composition id="Pilot" component={Pilot} durationInFrames={450} fps={30} width={1080} height={1920}/>;
registerRoot(Root);
