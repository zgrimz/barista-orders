/**
 * Barista → Settings: pick the new-order sound from the Media Library and
 * preview it. Plays the way the Barista Queue does (Web Audio, cut off at
 * the same length), so what you hear here is what baristas hear.
 */
( function () {
	const picker = document.querySelector( '[data-sound-picker]' );
	if ( ! picker ) {
		return;
	}
	const idField = picker.querySelector( '[data-sound-id]' );
	const nameEl = picker.querySelector( '[data-sound-name]' );
	const resetBtn = picker.querySelector( '[data-sound-reset]' );
	const errorEl = picker.querySelector( '[data-sound-error]' );
	const maxSeconds = Number( picker.dataset.max ) || 10;
	let audio = null;
	let playing = null;

	function showError( message ) {
		errorEl.textContent = message || '';
		errorEl.hidden = ! message;
	}

	function setSound( id, url, name ) {
		idField.value = id || 0;
		picker.dataset.url = url || '';
		nameEl.textContent = name || picker.dataset.builtin;
		resetBtn.hidden = ! id;
		showError( '' );
	}

	/** The queue's built-in two-note chime. */
	function chime() {
		const t = audio.currentTime;
		[ [ 880, 0 ], [ 1318.5, 0.16 ] ].forEach( ( [ freq, at ] ) => {
			const osc = audio.createOscillator();
			const gain = audio.createGain();
			osc.type = 'sine';
			osc.frequency.value = freq;
			gain.gain.setValueAtTime( 0.0001, t + at );
			gain.gain.exponentialRampToValueAtTime( 0.35, t + at + 0.02 );
			gain.gain.exponentialRampToValueAtTime( 0.0001, t + at + 0.45 );
			osc.connect( gain ).connect( audio.destination );
			osc.start( t + at );
			osc.stop( t + at + 0.5 );
		} );
	}

	async function play() {
		showError( '' );
		audio = audio || new ( window.AudioContext || window.webkitAudioContext )();
		await audio.resume().catch( () => {} );
		playing?.stop();
		playing = null;
		const url = picker.dataset.url;
		if ( ! url ) {
			chime();
			return;
		}
		try {
			const res = await fetch( url, { credentials: 'same-origin' } );
			if ( ! res.ok ) {
				throw new Error( res.status );
			}
			const buffer = await audio.decodeAudioData( await res.arrayBuffer() );
			playing = audio.createBufferSource();
			playing.buffer = buffer;
			playing.connect( audio.destination );
			playing.start( 0, 0, Math.min( buffer.duration, maxSeconds ) );
			if ( buffer.duration > maxSeconds ) {
				showError( `This sound is ${ Math.round( buffer.duration ) } seconds long, so the queue only plays the first ${ maxSeconds }.` );
			}
		} catch ( e ) {
			showError( 'This browser couldn’t play that file, so the queue would fall back to the built-in chime. Try an MP3.' );
			chime();
		}
	}

	let frame = null;
	picker.querySelector( '[data-sound-choose]' ).addEventListener( 'click', () => {
		if ( ! frame ) {
			frame = wp.media( {
				title: 'New order sound',
				button: { text: 'Use this sound' },
				library: { type: 'audio' },
				multiple: false,
			} );
			frame.on( 'select', () => {
				const file = frame.state().get( 'selection' ).first().toJSON();
				if ( ! /^audio\//.test( file.mime || '' ) ) {
					showError( 'That isn’t an audio file. Choose an MP3, M4A, WAV or OGG.' );
					return;
				}
				setSound( file.id, file.url, file.filename || file.title );
				play();
			} );
		}
		frame.open();
	} );

	picker.querySelector( '[data-sound-play]' ).addEventListener( 'click', play );

	resetBtn.addEventListener( 'click', () => {
		playing?.stop();
		setSound( 0, '', '' );
	} );
} )();
