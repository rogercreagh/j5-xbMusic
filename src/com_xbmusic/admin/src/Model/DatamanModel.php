<?php
/*******
 * @package xbMusic
 * @filesource admin/src/Model/DatamanModel.php
 * @version 0.1.1.2 20th November 2026
 * @author Roger C-O
 * @copyright Copyright (c) Roger Creagh-Osborne, 2025
 * @license GNU/GPLv3 http://www.gnu.org/licenses/gpl-3.0.html 
 ******/

namespace Crosborne\Component\Xbmusic\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;
use DirectoryIterator;
use Exception;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use SplFileObject;
use Crosborne\Component\Xbmusic\Administrator\Helper\XbmusicHelper;
use Crosborne\Component\Xbmusic\Administrator\Helper\XbcommonHelper;
use Crosborne\Component\Xbmusic\Administrator\Helper\Xbtext;
use Crosborne\Component\Xbmusic\Administrator\Helper\AzApi;


class DatamanModel extends AdminModel {

    protected $trackcatid = 0;
    protected $albumcatid = 0;
    protected $artistcatid = 0;
    protected $songcatid = 0;
    protected $usedaycat = 0;
    protected $defcats = [];
    //when creating alias with strURLsafe() punction, apostrophes and quotes get converted into hyphens - we don't want that
    protected $unwantedaliaschars = array("?","!",",",";",".","'","\"");
    protected $loglevel;
    protected $msglevel;
    
    public function getForm($data = array(), $loadData = true) {
        $form = $this->loadForm('com_xbmusic.dataman', 'dataman',
            array('control' => 'jform', 'load_data' => $loadData));
        if (empty($form)) {
            return false;
        }
        return $form;
        
    }
    
/************ IMPORT MUSIC FUNCTIONS ************/
    
    public function parseFilesCsv($csvfile, $stationid = 0){
        $basemusicfolder = ''; //JPATH_ROOT.'/xbmusic/'; //XbmusicHelper::$musicBase;
        if ($stationid > 0) {
            $basemusicfolder .= XbcommonHelper::getItemValue('#__xbmusic_azstations', 'mediapath', $stationid);           
        }
        $res = array('idadded'=>0,'idupdated'=>0, 'filesmissing'=>0, 
            'rows'=>0, 'filesfound'=>0, 'trksfound'=>0, 'errors'=>0);
        $missingfiles = '';
        $missingtracks = '';
        $errorlist='';
        $app = Factory::getApplication();
        $jip = $app->getInput();
        $post   = $jip->get('jform', 'array()', 'ARRAY');
        if ($filename != '') {
            $file = $filename;
        } else {
            $file = trim($post['csvfile']);
        }
        $stid = (int) $post['azstation'];
        if ($stid == 0) {
            $app->enqueueMessage('Please select station before importing','Warning');
            return $res;
        }
        
        $updateazids = (int) $post['updateazids'];
        $csvpathname = JPATH_ROOT.'/xbmusic-data/'.$file;
        $mediapath = JPATH_ROOT.'/xbmusic/';
        if ($stid > 0) {
            $station = XbcommonHelper::getItem('#__xbmusic_azstations', $stid);
            $mediapath .= $station->mediapath;
        }
        $logstr = "[IMPORT AZTRKIDS] Azuracst unique_ids to tracks.az_tid and song_id to tracks.az_sid"."\n";
        
    }
    
    /**
     * @name parseFilesMp3()
     * @desc takes either a folder path or a single filename or an array of filenames and parses the files ID3 data
     * prepends the logging infomation to a log file with current date in /xbmusic-data/logs/
     * @param string|array $files - if a string may be a folder or filename 
     * @param int $cattype
     * @return boolean|array false if failed or count of newtrks (all counts in log)
     */
    public function parseFilesMp3($files, $usedaycat = '') {
        $basemusicfolder = JPATH_ROOT.'/xbmusic/'; //XbmusicHelper::$musicBase;
        $dosubfolders = true;
        $maxitems = 60;
        $maxlevels = 6;
        $itemcnt = 0;
        $app = Factory::getApplication();
        $params = ComponentHelper::getParams('com_xbmusic');
        $msglevel = $params->get('msglevel',1);
        $this->usedaycat = ($usedaycat === '') ? $params->get('impcat','0') : $usedaycat;
        $this->defcats = XbmusicHelper::getDefaultItemCats($this->usedaycat);
        //start log
        $loghead = '[IMPORT TRKS ID3] Import ID3 Started '.date('H:i:s D jS M Y')."\n";
        $logfile = 'trkid3_import_'.date('Y-m-d').'.log';
        $logmsg = '';            //        }
        // set up counts for logging and start time
        $cnts = array('newtrk'=>0,'duptrk'=>0,'newalb'=>0,'newart'=>0,'newsng'=>0,'errtrk'=>0);
        $starttime = time();
        //are we doing a whole folder, or selected files?
        if (is_array($files)) {
            foreach ($files as $key=>$file) {
                $files[$key] = $basemusicfolder.$file;
            }            
        } elseif (is_string($files)) {
            //check if it is a file .mp3 or folder
            if (strtolower(substr($files, -4)) === '.mp3' ) {
                //we have a single file
                $files = array($basemusicfolder.$files);
            } else {              
                //we have a folder name with trailing slash
                $folder = $files;
                $files = [];
                if (trim($folder,'/') != '') {
                    //start by getting any mp3s in the base folder
                    $mp3list = $this->getMp3FileList($basemusicfolder.$folder);
                    $itemcnt = count($mp3list);
                    if ($itemcnt > $maxitems) {
                        $errmsg = Text::sprintf('%s mp3 files found which exceeds the limit (%s). Aborting scan.',$itemcnt,$maxitems);
                        if ($msglevel>1) $app->enqueueMessage($errmsg,'Error');
                        $logmsg .= $loghead.XBERR.$errmsg.XBENDLOG;
                        XbmusicHelper::writelog($logfile, $logmsg);
                        return false;
                    } else {
                        $files = $mp3list;
                        $msg = Text::sprintf('Found %s mp3s in %s',$itemcnt,$folder);
                        //$app->enqueueMessage($msg);
                        $logmsg .= $msg."\n";
                    }
                } //endif folder ok
                if ($dosubfolders) {
                    $subfolders = $this->getSubfolderList($basemusicfolder.$folder,0,$maxlevels,$maxitems, $itemcnt);
     //               $foldercnt = count($subfolders);
                    if ($itemcnt > $maxitems) {
                        $errmsg = Text::sprintf('%s mp3 files found which exceeds the limit (%s). Aborting scan.',$itemcnt,$maxitems);
                        if ($msglevel>1) $app->enqueueMessage($errmsg,'Error');
                        $logmsg .= $loghead.XBERR.$errmsg.XBENDLOG;
                        XbmusicHelper::writelog($logfile, $logmsg);
                        return false;
                    } else {
                        foreach ($subfolders as $folder) {
                            $mp3list = $this->getMp3FileList($folder);
                            $foundcnt = count($mp3list);
                            $files = array_merge($files,$mp3list);
                            $msg = Text::sprintf('Found %s mp3 files in %s and subfolders',$foundcnt,$folder);
                            if ($msglevel>3) $app->enqueueMessage($msg);
                            $logmsg .= $msg."\n";
                        }
                    }
                    
                }
            }           
        } else {
            // not a string and not an array - invalid
            $errmsg .= Text::_('XBMUSIC_INVALID_FILES_LIST');
            if ($msglevel>1) Factory::getApplication()->enqueueMessage($errmsg,'Error');
            $logmsg .= $loghead.XBERR.$errmsg.XBENDLOG;
            XbmusicHelper::writelog($logfile, $logmsg);
            return false;
        } //endif
        if (count($files)==0){
            $errmsg .= Xbtext::_('XBMUSIC_NO_MP3_FOUND',XBSP2 + XBTRL).$folder;
            if ($msglevel>2) Factory::getApplication()->enqueueMessage($errmsg,'Warning');
            $logmsg .= $loghead.XBWARN.$errmsg.XBENDLOG;
            XbmusicHelper::writelog($logfile, $logmsg);
            return false;
        } if (count($files)>50) {
            //we're going to take the first 50 files and save the remainer in user state to be done after this lot is saved
            $partiallist = true;
            $filestodo = $files;
            $files = array_splice($filestodo, 0, 50);
            $app->setUserState('com_xbmusic.dataman.files',$filestodo);
        } else {
            $partiallist = false;
            $app->setUserState('com_xbmusic.dataman.files',null);
            
        }
        
        
        // ok we're going to iterate through the files
        // $logmsg .= $file."\n";
        if ($msglevel>3) $app->enqueueMessage('parsing '.count($files));
        foreach ($files as $file) {
            $logmsg .= $this->parseID3($file, $cnts);
        }
        //update the log file with counts at the top
        $loghead .= '[SUM] '.$cnts['newtrk'].' new tracks, '.$cnts['duptrk'].' duplicates'."\n";
        $loghead .= '[SUM] '.$cnts['newalb'].' new albums, '.$cnts['newart'].' new artists, '.$cnts['newsng'].' new songs, '."\n";
        $loghead .= '[SUM] Elapsed time '.date('s', time()-$starttime).' seconds'."\n";
        $loghead .= XBENDITEM;
        $logmsg = $loghead.$logmsg.XBENDLOG;
        XbmusicHelper::writelog($logfile, $logmsg);
        return $cnts['newtrk'];
    } //end parseFilesMp3()
    
    /**
     * @name getMp3FileList()
     * @desc gets an array of all files in a folder
     * @param string $folder
     * @param string $ext
     * @return string[]
     */
    private function getMp3FileList($folder, $ext = 'mp3') {
        //$folder must be full path
        $mp3list =[];
        $dirit = new \DirectoryIterator($folder);
        foreach ($dirit as $fileinfo) {
            if (strtolower($fileinfo->getExtension()) == $ext) {
                $mp3list[] = $folder.$fileinfo->getFilename();
            }
        }
        return $mp3list;
    }
    
    private function getSubfolderList($folder, $level, $maxlevels, $maxitems, &$itemcnt) {
        //            Factory::getApplication()->enqueueMessage('in getSubfolderList level: '.$level.' maxfolders: '.$maxitems.' itemcnt: '.$itemcnt.'- folder: '.$folder);
        $level ++;
        if ($level == $maxlevels) {
            Factory::getApplication()->enqueueMessage('Maximum depth reached, will not check subfolders','Warning');
        }
        $subfolderlist = [];
        
        $items = scandir($folder);
        $subcnt = 0;
        
        foreach ($items as $item) {
            if ($item == '..' || $item == '.') continue;
//            if (is_dir($folder . $item)) $subcnt ++;
            if (pathinfo($item,PATHINFO_EXTENSION) == 'mp3') $itemcnt++;
        }
        if ($itemcnt > $maxitems) {
            //            Factory::getApplication()->enqueueMessage('Item limit exceeded ('.$itemcnt.' &gt; '.$maxitems.'). Ending scan','Error');
            return [];
        }
        foreach ($items as $item) {
            if ($item == '..' || $item == '.') continue;
            if (is_dir($folder . $item)) {
                $subfolderlist[] = $folder.$item.'/';
                if ($level < $maxlevels) {
                    $subsublist = $this->getSubFolderList($folder.$item.'/',$level, $maxlevels, $maxitems, $itemcnt);
                    $subfolderlist = array_merge($subfolderlist, $subsublist);
                }
            }
        }
        //            Factory::getApplication()->enqueueMessage('done getSubfolderList - subfolders: '.count($subfolderlist).' in '.basename($folder).' items: '.$itemcnt);
        return $subfolderlist;
        
    }
    
    /**
     * @name parseID3()
     * @desc reads ID3 info from an mp3 file and if found creates track, album, artists and songs and saves the image file
     * @param string $filepathname - the filepathname from the JPATH_ROOT/xbmusic/ folder. It must exist if from file selector
     * @param array $cnts - updated with the counts of items porcessed
     * @return string - the loging info to be appended to the log file
     */
    public function parseID3(string $filepathname, array &$cnts) {
        //we'll need the params for category allocation and handling genres and image files
        // The track is new so can use model with song and artist lists
        // album, song and artist may not be new in which case need to append links not in model
        $params = ComponentHelper::getParams('com_xbmusic');
        $urlhandling = $params->get('urlhandling',[]);
        $dotrackurl = (key_exists(0, $urlhandling)) ? true : false;
        $dosongurl = (key_exists(1, $urlhandling)) ? true : false;
        $doalbumurl = (key_exists(2, $urlhandling)) ? true : false;
        $doartisturl = (key_exists(3, $urlhandling)) ? true : false;
        $loglevel = $params->get('loglevel',3);
        $msglevel = $params->get('msglevel',1);
        $app = Factory::getApplication();
        //start the logging for this file
        $ilogmsg = '[IMPORT BULK] '.str_replace(JPATH_ROOT.'/xbmusic/','',$filepathname)."\n";
        $enditem = " -------------------------- \n";
        $newmsg = Text::_('XBMUSIC_NEW_ITEMS_CREATED').':<br />';
        $trackdata = []; //only one track per file
        

// 1. check if filepathname already in database, if it exists already then exit
        if ( $tid = XbcommonHelper::checkValueExists($filepathname, '#__xbmusic_tracks', 'filepathname')) {
            $msg = Text::_('XBMUSIC_TRACK_IN_DB').Xbtext::_($tid,XBSP1 + XBDQ);
            $ilogmsg .= XBERR.$msg.$enditem;
            $cnts['duptrk'] ++;
            if ($msglevel>1) $app->enqueueMessage(trim($msg),'Error');
            return $ilogmsg;
        }
// 2. set track->pathname and track->filename, if filename exists then warning
        // check if same filename exists in a different folder - import it anyway and warn 
        $fpathinfo = pathinfo($filepathname);
        if ( $fid = XbcommonHelper::checkValueExists($fpathinfo['basename'], '#__xbmusic_tracks', 'filename')) {  
            $fpath = XbcommonHelper::getItemValue('#__xbmusic_tracks', 'filepathname', $fid);
            $msg = Text::_('XBMUSIC_FILENAME_IN_DB').Xbtext::_($fpath,7).Text::_('XBMUSIC_WITH_TKID').Xbtext::_($fid,XBDQ + XBNL);
            $ilogmsg .= XBWARN.$msg;
            $msg2 = Xbtext::_('XBMUSIC_IMPORTING_ANYWAY',XBNL + XBTRL);
            if ($msglevel>2) $app->enqueueMessage(trim($msg).'<br />'.trim($msg2),'Warning');
            $ilogmsg .= XBWARN.$msg2;
        }
        
//3. okay, now get the id3 data
        $filedata = XbmusicHelper::getFileId3(($filepathname));
        
        if (!isset($filedata['id3tags']['title'])) { //could add any other required elements to the isset() function
            $msg = Xbtext::_('XBMUSIC_NO_TRACK_TITLE_IN_ID3',XBNL + XBTRL);
            $ilogmsg .= XBERR.$msg.$enditem;
            $cnts['errtrk'] ++;
            if ($msglevel>1) $app->enqueueMessage(trim($msg),'Error');
            return $ilogmsg;          
        }

//4. get the basic trackdata from id3
        $id3data = XbmusicHelper::id3dataToItems($filedata['id3tags'],$ilogmsg);
        if (isset($id3data['trackdata'])) {
            
 //           $trackdata = $this->parseTrackdata($id3data['trackdata']);
            $genreids = [];
            $trackdata = $id3data['trackdata'];
            $trackdata['filepathname'] = $filepathname;
            $trackdata['filename'] = $fpathinfo['basename']; // TODO this is potentislly redundasnt
            // get genres list, catids are defined above in parseFilesMp3()
            $optalbsong = $params->get('genrealbsong',0);
            $optcattag = $params->get('genrecattag',2);
            if (isset($id3data['genres'])) {
                $genreids = array_column($id3data['genres'],'id');
                //usedaycat will take priority
                if (($this->usedaycat == 0) && ($optcattag & 1)) {
                    //first check if we already have a cat for the genre
                    $thisgid = XbcommonHelper::getCatByAlias($id3data['genres'][0]['alias'])->id;
                    if (is_null($thisgid)) {
                        //get Genre in Tracks category
                        $gcat = XbcommonHelper::getCatByAlias('genres');
                        if ($gcat->id > 0) {
                            $gid = $gcat->id;
                        } else {
                            //we need to create the Tracks/Genres category
                            $tcat = XbcommonHelper::getCatByAlias('tracks');
                            $gpid = ($tcat->id > 0) ? $tcat->id : 1; //if the tracks category has been deleted fallback to root
                            $gid = XbcommonHelper::getCreateCat(array('title'=>'MusicGenres', 'alias'=>'musicgenres', 'parent_id'=>$gpid),true)->id;
                        }
                        $thisgid = XbcommonHelper::getCreateCat(array('title'=>$id3data['genres'][0]['title'], 'alias'=>$id3data['genres'][0]['alias'], 'parent_id'=>$gid),true)->id;
                    }
                    $trackdata['catid'] = $thisgid;
                    
                } else {
                    $trackdata['catid'] = $this->defcats['track'];
                }
            } else {
                $trackdata['catid'] = $this->defcats['track'];
            }
            
            if (isset($filedata['audioinfo']['playtime_seconds'])) $trackdata['duration'] = (int)$filedata['audioinfo']['playtime_seconds'];
            
            if (isset($id3data['genres'])) $trackdata['tags'] = $genreids;
            
            if (isset($filedata['imageinfo']['data'])){
                $imgdata = $filedata['imageinfo'];
                unset($filedata['imageinfo']['data']);
            }
            //save json encoded filedata with track for reference
            $trackdata['id3tags'] = json_encode($filedata['id3tags']);
            $trackdata['fileinfo'] = json_encode($filedata['fileinfo']);
            $trackdata['audioinfo'] = json_encode($filedata['audioinfo']);
            //imageinfo is added to track after the image has been parsed

//4. get the song creating as necessary and make array song id to link to track, artist and album
            if (isset($id3data['songdata'])) {
                //create songs
                $songlinks = array(); //will be linked to album and artist once we have ids
                foreach ($id3data['songdata'] as $song) {                   
                    $song['catid'] = $this->defcats['song'];
                    if ($optalbsong & 1) $song['tags'] = $genreids;
                    $song['id'] = XbmusicHelper::createMusicItem($song, 'song');  
                    if ($song['id']=== false) {
                        $msg = Text::_('XBMUSIC_FAILED_SAVE_SONG').Xbtext::_($song['title'],XBSP1 + XBDQ + XBNL);
                        $ilogmsg .= XBERR.$msg;
                        if ($msglevel>1) $app->enqueueMessage(trim($msg),'Error');                         
                    } elseif ($song['id'] >0) {
                        $cnts['newsng'] ++;
                        $msg = Xbtext::_('XBMUSIC_NEW_SONG_SAVED',XBSP2 + XBTRL).'. Id:'.$song['id'].Xbtext::_($song['title'],XBSP1 + XBDQ + XBNL);
                        if ($loglevel==4) $ilogmsg .= XBINFO.$msg;
                        $newmsg .= (trim($msg).'<br />');
                    } else {
                        $msg = Text::_('XBMUSIC_SONG_ALREADY_DB').Xbtext::_($song['title'],XBSP3 + XBDQ).Xbtext::_('XBMUSIC_SONG_ALREADY_DB2',XBNL + XBTRL);
                        $ilogmsg = XBWARN.$msg;
                        if ($msglevel>2) $app->enqueueMessage(trim($msg),'Warning');
                        $song['id'] = $song['id'] * -1;
 //                       if ($optalbsong & 1) $gadd = XbcommonHelper::addTagsToItem('com_xbmusic.song', $song['id'], $genreids);
 //                       if ($loglevel==4) $ilogmsg .= XBINFO.$gadd.Xbtext::_('XBMUSIC_GENRES_TO_SONG',XBSP3 + XBTRL).$song['id'].': '.Xbtext::_($song['title'],XBDQ + XBNL);
                    }
                    if ($song['id']>0) {
                        $link = array('song_id'=>$song['id']);
                        $link['role'] = '1. Full Track';
                        $link['note'] = '';
                        $songlinks[] = $link; 
                        if ($dosongurl) {
                            foreach ($id3data['urls'] as $url) {
                                XbmusicHelper::addExtLink($url, 'song', $song['id']);
                            }
                        }
                    }
                }
                $trackdata['songlist'] = $songlinks;
            }
            
//5. get the artist(s) and create as necessary. make list of artists to link to track, album and song
            //we may have multiple artists
            if (isset($id3data['artistdata'])) {
                $artistlinks =[];
                foreach ($id3data['artistdata'] as &$artist) {
                    $artist['catid'] = $this->defcats['artist'];
                    $artist['songlist'] = $songlinks;
//                     if (isset($id3data['url'])) {
//                         $artist['url'] = $id3data['url'];
// //                         if (array_search($trackdata['url'], array_column($artist['ext_links'], 'link_url'))===false) {
// //                             $artist['ext_links']['ext_links0']= array('link_text'=>'internet', 
// //                                 'link_url'=>$trackdata['url'],
// //                                 'link_desc'=>Text::sprintf('XBMUSIC_LINK_FOUND_IN_ID3', $trackdata['title'])
// //                             );
                           
// //                         }
//                     }
                    $artist['id'] = XbmusicHelper::createMusicItem($artist, 'artist');
                    if ($artist['id'] === false) {
                        $msg = Text::_('XBMUSIC_ARTIST_SAVE_FAILED').Xbtext::_($artist['title'],13);
                        $ilogmsg .= XBERR.$msg;
                        if ($msglevel>1) $app->enqueueMessage(trim($msg),'Error');
                    } elseif ($artist['id'] > 0) {
                        $cnts['newart'] ++;
                        $msg = Xbtext::_('XBMUSIC_ARTIST_NEW_SAVED',XBSP2 + XBTRL).'id: '.$artist['id'].Xbtext::_($artist['name'],XBSP1 + XBDQ + XBNL);
                        if ($loglevel==4) $ilogmsg .= XBINFO.$msg;
                        $newmsg .= (trim($msg).'<br />');
                    } else { 
                        if ($loglevel==4) $ilogmsg .= XBINFO.Text::_('XBMUSIC_ARTIST_EXISTS').Xbtext::_($artist['name'],XBSP1 + XBDQ + XBNL);
                        $artist['id'] = $artist['id'] * -1;
                    }
                    if ($artist['id']>0) { 
                        $artistlinks[] = array('artist_id'=>$artist['id'], 'role'=>'', 'note'=>''); 
                        if ($doartisturl) {
                            foreach ($id3data['urls'] as $url) {
                                XbmusicHelper::addExtLink($url, 'artist', $artist['id']);
                            }
                        }
                    }                   
                }
                //only one new track so ok to use artist list in model 
                $trackdata['artistlist'] = $artistlinks;
            }
            
//6. Create image file if available
            if (($imgdata['data'])){
                // filename will be "albums/X/album-alias_sortartist.ext" or "singles/track-alias_sortartist.ext"
                // saved in "images/xbmusic/artwork/albums/[initial letter of album title]/"
                // if track has no album then filename "track-title_sortartist.ext" and save in artwork/singles/
                $imgfilename = '/images/xbmusic/artwork/';
                if (isset($id3data['albumdata']['alias'])) {
                    $imgfilename .= 'albums/'.strtolower($id3data['albumdata']['alias'][0]).'/'.$id3data['albumdata']['alias'];
                } else {
                    $imgfilename .= 'singles/'.$trackdata['alias'];
                    if (isset($trackdata['sortartist'])) $imgfilename .= '_'.$trackdata['sortartist'];
                }
                $imgext = XbcommonHelper::imageMimeToExt($imgdata['image_mime']);
                $imgfilename = $imgfilename.'.'.$imgext;
                $test = JPATH_ROOT.$imgfilename;
//                if (file_exists($test)) {
//                    $imgurl = Uri::root().ltrim($imgfilename,'/');
//                } else {
                    $imgurl = XbmusicHelper::createImageFile($imgdata, $imgfilename, $ilogmsg);                  
//                }
//                $app->enqueueMessage('img: '.$test.'<br />'.$imgurl);
                unset($imgdata['data']);
                if ($imgurl !== false) {
                    $imgdata['imagetitle'] = $imgdata['picturetype'];
                    $imgdata['imagedesc'] = $imgdata['description'];
                    $trackdata['imgurl'] = $imgurl;
                    $trackdata['imageinfo'] = json_encode($imgdata);
                } else {
                    $msg = Xbtext::_('XBMUSIC_ARTWORK_CREATE_FAILED',XBNL + XBTRL);
                    $ilogmsg .= XBWARN.$msg;
                    if ($msglevel>2) $app->enqueueMessage(trim($msg),'Warning');
                }
            } //end ifset image data

//7. get album data and create album if necessary
            if (isset($id3data['albumdata'])) {
                $albumdata = $id3data['albumdata'];
                $albumdata['catid'] = $this->defcats['album'];                
                if ($imgurl != false) {
                    $albumdata['imgurl'] = $imgurl;
                    if (isset($imgdata)) $albumdata['imageinfo'] = $imgdata;                   
                }
                if ($optalbsong > 1) $albumdata['tags'] = $genreids;
                $albumdata['id'] = XbmusicHelper::createMusicItem($albumdata, 'album');
                if ($albumdata['id']===false) {
                    $msg = Text::_('XBMUSIC_ALBUM_SAVE_FAILED').Xbtext::_($albumdata['title'],XBSP1 + XBDQ + XBNL);
                        $ilogmsg .= XBERR.$msg;
                        if ($msglevel>1) $app->enqueueMessage($msg,'Error');                       
                } elseif ($albumdata['id']>0) { 
                    $cnts['newalb'] ++;                       
                    $msg = Text::_('XBMUSIC_ALBUM_SAVED').Xbtext::_($albumdata['title'],XBSP1 + XBDQ + XBNL);
                    if ($loglevel==4) $ilogmsg .= XBINFO.$msg;
                    $newmsg .= trim($msg).'<br />';
                } else { //this implies the album alias already exists
                    $albumdata['id'] = $albumdata['id'] * -1;
                }
                if ($albumdata['id']!==false) {
                    if ($doalbumurl) {
                        foreach ($id3data['urls'] as $url) {
                            XbmusicHelper::addExtLink($url, 'album', $albumdata['id']);
                        }
                    }
                }
                if ($optalbsong > 1) {
//                    $gadd = XbcommonHelper::addTagsToItem('com_xbmusic.album', $albumdata['id'], $genreids);
//                   if ($loglevel==4) $ilogmsg .= XBINFO.$gadd.Xbtext::_('XBMUSIC_GENRES_TO_ALBUM',XBSP3 + XBTRL).$albumdata['id'].': '.Xbtext::_($albumdata['title'],XBDQ + XBNL);
                }
             }
           
//8. finally we can add links to track and save it
            if ($albumdata['id']>0) {
                $trackdata['album_id'] = $albumdata['id'];
            }
            $trackdata['songlist'] = $songlinks;
            $trackdata['artistlist'] = $artistlinks;
            if (XbcommonHelper::checkValueExists($trackdata['alias'], '#__xbmusic_tracks', 'alias')) {
                $append = '';
                if (key_exists('sortartist',$trackdata)) $append = $trackdata['sortartist'];
                if ($trackdata['album_id'] > 0) $append .= ' '.$albumdata['alias'];
                if ($append != '') $append = ' ['.$append.']';
                $trackdata['alias'] = XbcommonHelper::makeUniqueAlias($trackdata['alias'].$append, '#__xbmusic_tracks');
                //$msg .= ' - '.Text::sprintf('Trying save with alias %s',$trackdata['alias']);               
            }
            $trackdata['id'] = XbmusicHelper::createMusicItem($trackdata, 'track');
            if ($trackdata['id']=== false) {
                $msg = Text::_('XBMUSIC_TRACK_SAVE_FAILED').Xbtext::_($trackdata['title'],XBSP1 + XBDQ + XBNL);
                $ilogmsg .= XBERR.$msg;
                if ($msglevel>1) $app->enqueueMessage(trim($msg),'Error');
            } elseif ($trackdata['id'] >0) {
                $cnts['newtrk'] ++;
                $msg = Xbtext::_('XBMUSIC_TRACK_SAVED',XBSP2 + XBTRL).'. Id:'.$trackdata['id'].Xbtext::_($trackdata['title'],XBSP1 + XBDQ + XBNL);
                if ($loglevel==4) $ilogmsg .= XBINFO.$msg;
                $newmsg .= trim($msg).'<br />';
                if ($msglevel>3) $app->enqueueMessage($newmsg,'Success');
             //   $ilogmsg .= XBINFO.XbmusicHelper::addItemLinks($trackdata['id'],$songlinks, 'track','tracksong')."\n";
                if ($dotrackurl) {
                    foreach ($id3data['urls'] as $url) {
                        XbmusicHelper::addExtLink($url, 'track', $trackdata['id']);
                    }
                }
            } else {
                //hang on can this happen - track already exist?
                $msg .= ' : '.Text::_('XBMUSIC_TRACK_SAVE_FAILED').Xbtext::_($trackdata['title'], XBSP1 + XBDQ + XBNL);
                $ilogmsg .= XBERR.$msg;
                $newmsg .= trim($msg).'<br />';
                if ($msglevel>1) $app->enqueueMessage(trim($msg),'Error');
                
                //   $ilogmsg .= XBINFO.XbmusicHelper::addItemLinks($trackdata['id'],$songlinks, 'track','tracksong')."\n";
            }
             
        } //end if iset id3data[trackdata]
        return $ilogmsg;
    } //end parseID3()
        
    private function parseTrackdata($id3trackdata) {
        
    }
    
    private function parseAlbumdata($id3albumdata) {
        
    }
    
    private function parseArtistdata($id3artistdata) {
        
    }
    
    private function parseSongdata($id3songdata) {
        
    }
    
    private function createImageFile($id3imgdata) {
        
    }

    /************ AZURACAST FUNCTIONS ************/

    public function readHistoryJson(string $filename='') {
        $res = array('total'=>0, 'added'=>0, 'dupes'=>0,'notfound'=>0, 'errors'=>0);        
        $missingazids = '';
        $errorlist = '';
        
        $app = Factory::getApplication();
        $jip = $app->getInput();
        $post   = $jip->get('jform', 'array()', 'ARRAY');
        if ($filename != '') {
            $file = $filename;
        } else {
            $file = trim($post['jsonfile']);
        }
        $stid = (int) $post['azstation'];
        if ($stid == 0) {
            $app->enqueueMessage('Please select station before importing','Warning');
            return $res;
        }
        $logstr = "[IMPORT AZTRKHIST] Azuracast song history to #__xbmusic_aztrack_history"."\n";
        $historytxt = file_get_contents(JPATH_ROOT.'/xbmusic-data/'.$file);
        if ($historytxt === false) {
            $app->enqueueMessage('Error reading /xbmusic/'.$file, 'Error');
            return $res;
        }
        $history = json_decode($historytxt);
        if (is_null($history)) {
            $app->enqueueMessage('Error decoding json<br />'.$historytext, 'Error');
            return $res;
        }
        $end = date('Y-m-d H:i:s', $history[0]->played_at);
        $start = date('Y-m-d H:i:s', end($history)->played_at);
        reset($history);
        $logstr .= XBSUM.'From : '.$start.' to '.$end."\n";
        $logstr .= XBSUM.'Source file: '.$file."\n";
        $logstr .= XBSUM.'Imported at '.date('H:i:s D jS M Y')."\n";
//        Factory::getApplication()->enqueueMessage(str_replace("\n", '<br />', $logstr));
        $db = $this->getDatabase();
        $query = $db->getQuery(true);
        $query->insert($db->qn('#__xbmusic_aztrack_history'));
        $colarr =  array('track_id','az_sid','st_id','az_sh_id',
            'playtime','playlist_id','az_playlist','note');        
        $query->columns(implode(',',$db->qn($colarr)));
        
        foreach ($history as $event) {
            $res['total'] ++;
            $trk = XbcommonHelper::getItem('#__xbmusic_tracks',$event->song->id,'az_sid');
            if ($trk) {
                $tid = $trk->id;
                if (XbcommonHelper::getItem('#__xbmusic_aztrack_history', $event->sh_id, 'az_sh_id')) {                    
                    //this history event already imported;
                    $res['dupes'] ++;
                } else {
                    $query->clear('values');
                    $pl = XbcommonHelper::getItem('#__xbmusic_azplaylists', XbcommonHelper::makeAlias($event->playlist), 'title');
                    $plid = ($pl) ? $pl->id : 0;
                    $values = array(
                        $db->q($tid), $db->q($event->song->id), $db->q($stid), $db->q($event->sh_id), 
                        $db->q(date('Y-m-d H:i:s', $event->played_at)),
                        $db->q($plid), $db->q($event->playlist), $db->q(json_encode($event))
                    );                   
                    $query->values(implode(',',$values));
                    try {
                        $db->setQuery($query);
                        $addok = $db->execute();
                    } catch (\Exception $e) {
                        $app->enqueueMessage($e->getCode().' '.$e->getMessage().'<br />'. $query>dump(),'Error');
                    } finally {
                        if ($addok) { 
                            $res['added'] ++; 
                        } else { 
                            $res['errors'] ++;
                            $errorlist .= $event->song->id.', "'.$event->song->text."\"\n";
                        }                       
                    } //end try
                } //end if dupe
            } else {                
                // if az_sid not in database
                $res['notfound'] ++;
                $missingazids .= $event->song->id.', "'.$event->song->text."\"\n";
            } //end if trk
        } //end foreach
        $logstr .= XBSUM.' Rows: '.$res['total'];
        $logstr .= ', Added: '.$res['added'].', Missing IDs: '.$res['notfound'].', Duplicate History: '.$res['dupes'];
        $logstr .= ', Errors: '.$res['errors']."\n";
        if ($res['notfound']>0) {
            $logstr .= " ____________________\n".XBWARN." ".$res['notfound']." Missing Ids\n";
            $logstr .= $missingazids;
            if ($post['expmissids'] == '1' ) {
                //for this we can just write the missing files list to file, csv not required
                $missidlistname = JPATH_ROOT.'/xbmusic-data/'.'tracksongids_missing_'.date('Y-m-d').'.txt';
                $missidlistname = XbcommonHelper::makeUniqueFilename($missidlistname);
                $f = fopen($missidlistname, 'w');
                fwrite($f, $missingazids);
                fclose($f);
                $logstr .= XBWARN." missing id list written to /xbmusic-data/".pathinfo($missidlistname, PATHINFO_BASENAME);
                $logstr .= "\n";
            }
        }
        if ($res['errors']>0) {
            $logstr .= " ____________________\n".XBERR." Errors\n";
            $logstr .= $errorlist;
        }
        $logstr .= "\n ============================ \n\n";
        $logfile = 'azhistory_import_'.date('Y-m-d').'.log';
        $app->setUserState('com_xbmusic.dataman.logfile', $logfile);
    
        XbmusicHelper::writelog($logfile, $logstr);
        
        return $res;     
    }
    
     /**
     * @name updateAzTrkIds
     * @desc reads csv file containing cols for 'path' and 'unique_id' for mp3file name and azuracst id
     * Adds missing ids to tracks table. Option from input to update any changed ones and get staion path
     * Will default to Add only and mp3 under /xbmusic with not station path
     * Will write results to log file and alert to screen
     * @param string $filename - if absent will get filename from input
     * returns array of counts
     */
    public function updateAzTrkIds($filename = '') {
        $res = array('idadded'=>0,'idupdated'=>0, 'filesmissing'=>0, 'trksmissing'=>0, 
            'rows'=>0, 'filesfound'=>0, 'trksfound'=>0, 'errors'=>0);
        $missingfiles = '';
        $missingtracks = '';
        $errorlist='';
        $app = Factory::getApplication();
        $jip = $app->getInput();
        $post   = $jip->get('jform', 'array()', 'ARRAY');
        if ($filename != '') {
            $file = $filename;
        } else {
            $file = trim($post['csvfile']); 
        }
        $stid = (int) $post['azstation'];
        if ($stid == 0) {
            $app->enqueueMessage('Please select station before importing','Warning');
            return $res;
        }
        
        $updateazids = (int) $post['updateazids'];
        $csvpathname = JPATH_ROOT.'/xbmusic-data/'.$file;
        $mediapath = JPATH_ROOT.'/xbmusic/';
        if ($stid > 0) {
            $station = XbcommonHelper::getItem('#__xbmusic_azstations', $stid);
            $mediapath .= $station->mediapath;
        }
        $logstr = "[IMPORT AZTRKIDS] Azuracst unique_ids to tracks.az_tid and song_id to tracks.az_sid"."\n";
        $logstr .= XBSUM.' Source file: '.$file."\n";
        $logstr .= XBSUM.' Imported at '.date('H:i:s D jS M Y')."\n";       
        $data = $this->readSmallCsv($csvpathname);
        if (!empty($data)) {
           $missingtracksrows = [array_keys($data[0])];
           $db = $this->getDatabase();
           $query = $db->getQuery(true);
           foreach ($data as $row) {
               $res['rows'] ++;
               $thisfile = $mediapath.$row['path'];
               if (file_exists($thisfile)) {
                   $res['filesfound'] ++;
                   // check if file is in database
                   $item = XbcommonHelper::getItem('#__xbmusic_tracks', $thisfile,'filepathname');
                   if (is_null($item)) {
                       // add file to needs importing list
                       $res['trksmissing'] ++;
                       $missingtracks .= $thisfile . "\n";
                       $missingtracksrows[] = $row;
                   } else {
                       $res['trksfound'] ++;
                       $query->clear();
                       $query->update($db->qn('#__xbmusic_tracks'));
                       $query->set($db->qn('az_tid').' = '.$db->q($row['unique_id']));
                       $query->set($db->qn('az_sid').' = '.$db->q($row['song_id']));
                       $query->where($db->qn('id').' = '.$db->q($item->id));
                       $db->setQuery($query);
                       if (empty($item->az_tid) || ($item->az_tid == '0')) {
                           try {
                               $ret = $db->execute();
                           } catch (Exception $e) {
                               $errorlist .= 'Error in updateAzTrkIds().add'."\n".$e->getMessage()."\n".$query->dump()."\n";
                           }
                           if ($ret) {
                               $res['idadded'] ++;
                           } else {
                               $res['errors'] ++;
                               $errorlist .= XBERR.' Add az_ids failed : '.$item->id.' : '.$item->title."\n";
                           }                           
                       } elseif ($updateazids > 0)  { 
                           try {
                               $ret = $db->execute();
                           } catch (Exception $e) {
                               $errorlist .= 'Error in updateAzTrkIds().update'."\n".$e->getMessage()."\n".$query->dump()."\n";
                           }
                           if ($ret) {
                                   $res['idupdated'] ++;
                           } else {
                               $res['errors'] ++;
                               $errorlist .= XBERR.' Update az_ids failed : '.$item->id.' : '.$item->title."\n";
                           }
                       }
                   } // end missing track                  
               } else {
                   // add file to list needing fetching and importing
                   $res['filesmissing'] ++;
                   $missingfiles .= $thisfile."\n";
               } //end file_exists
           } //endforeach           
           $logstr .= XBSUM.' Rows: '.$res['rows'].', Missing Files: '.$res['filesmissing'].', Files found: '.$res['filesfound'];
           $logstr .= ', Missing Tracks: '.$res['trksmissing'].', Tracks found: '.$res['trksfound'];
           $logstr .= ', Added: '.$res['idadded'].', Updated: '.$res['idupdated'].', Errors: '.$res['errors']."\n";
           if ($res['filesmissing']>0) {
               $logstr .= " ____________________\n".XBWARN." ".$res['filesmissing']." Files Missing\n";
               $logstr .= $missingfiles;
               if ($post['expmissfiles'] == '1' ) {
                   //for this we can just write the missing files list to file, csv not required
                   $missfilelistname = JPATH_ROOT.'/xbmusic-data/'.'files_missing_'.date('Y-m-d').'.txt';
                   $missfilelistname = XbcommonHelper::makeUniqueFilename($missfilelistname);
                   $f = fopen($missfilelistname, 'w'); 
                   fwrite($f, $missingfiles);
                   fclose($f);
                   $logstr .= XBWARN." missing files list written to /xbmusic-data/".pathinfo($missfilelistname, PATHINFO_BASENAME);
                   $logstr .= "\n";
               }
           }
           if ($res['trksmissing']>0) {
               $logstr .= " ____________________\n".XBWARN." ".$res['trksmissing']."Tracks Missing\n";
               $logstr .= $missingtracks;
               if ($post['expmisstrks'] == '1' ) {
                   //for this we need to generate a csv, but we will use the lines
                   $filesimportlistname = JPATH_ROOT.'/xbmusic-data/'.'files_to_import_'.date('Y-m-d').'.txt';
                   $filesimportlistname = XbcommonHelper::makeUniqueFilename($filesimportlistname);
                   $this->writeCsv($filesimportlistname, $missingtracksrows);
               }
           }
           if ($res['errors']>0) {
               $logstr .= " ____________________\n".XBERR." Errors\n";
               $logstr .= $errorlist;
           }
        } else {
            $logstr .= XBSUM.' No data read from file'."\n";
        } // end data ok
        $logstr .= "\n =========================== \n\n";
        $logfile = 'azids_import_'.date('Y-m-d').'.log';
        $app->setUserState('com_xbmusic.dataman.logfile', $logfile);
        
        XbmusicHelper::writelog($logfile, $logstr);          
//        Factory::getApplication()->enqueueMessage(str_replace("\n", '<br />', $logstr));

        return $res;
    }
   
    public function getAzStations() {
        $api = new AzApi();
        if ($api->getStatus() == false)  return false;
        return $api->azStations();
    }
    
    /**
     * @name importAzStation()
     * @desc creates or updates a single station with details from Azuracast 
     * @desc using the curent config credentials
     * @param int $azstid
     * @return int|object - id of new/updated dbstation is ok or error object if fails
     */
    public function importAzStation(int $azstid) {
//        $params = ComponentHelper::getParams('com_xbmusic');
//        $azurl = $params->get('az_url');
        $api = new AzApi();
        $azstation = $api->azStation($azstid);
        if (isset($azstation->code))
            return $azstation;            
        //now test if dbstastion exists ? update ELSE create
        $dbstid = $this->getDbStid(trim($azstation->url,'/'), $azstation->id);
        if ($dbstid > 0) {
            $res = $this->updateDbStation($dbstid,$azstation);
        } else {
            $res = $this->createDbStation($azstation);
        }
        return $res;
    }
    
    /**
     * @name getDbStid()
     * @desc returns the id of a station in the db which has the given azurl and azid
     * @param string $azurl
     * @param int $azstid
     * @return int|NULL null if the query fails
     */
    public function getDbStid(string $azurl, int $azstid) {
        $db = $this->getDatabase();
        $query = $db->getQuery(true);
        $query->select('id');
        $query->from('#__xbmusic_azstations');
        $query->where($db->qn('az_url').' = '.$db->quote($azurl).' AND '.$db->qn('az_stid').' = '.$db->q($azstid));
        $db->setQuery($query);
        return $db->loadResult();       
    }
    
    /**
     * @name updateDbStation()
     * @replaces the azuracast data in a station with a fresh copy
     * @param int $dbstid
     * @param object $azstation
     * @return \Exception|boolean true if okay
     */
    public function updateDbStation(int $dbstid,object $azstation) {
        $params = ComponentHelper::getParams('com_xbmusic');
        $msglevel = $params->get('msglevel',1);
        $app = Factory::getApplication();
        $api = new AzApi();
        $apikey = $api->getApikey();
        $azurl = $api->getAzurl();
        $apiname = $api->getApicomment();
        // we need to update title alias apikey apiname azstream website azplayer description az info modified modified_by    
        $db = $this->getDatabase();
        $conditions = array('title='.$db->q($azstation->name), 'alias='.$db->q($azstation->shortcode),
            'az_stid='.$db->q($azstation->id), 
            'az_stream='.$db->q($azstation->listen_url), 'website='.$db->q($azstation->url),
            'az_player='.$db->q($azstation->public_player_url), 'description='.$db->q($azstation->description), 
            'az_info='.$db->q(json_encode($azstation)), 
            'modified='.$db->q(Factory::getDate()->toSql()), 'modified_by='.$db->q($this->getCurrentUser()->id));
        
        $query = $db->getQuery(true);
        $query->update($db->qn('#__xbmusic_azstations'));
        $query->set($conditions);
        $query->where($db->qn('id').' = '.$db->q($dbstid));
        try {
            $db->setQuery($query);
            $res = $db->execute();
        } catch (\Exception $e) {
            if ($msglevel>1) $app->enqueueMessage($e->getCode().' '.$e->getMessage().'<br />'. $query>dump(),'Error');
            return $e;
        }
        if ($msglevel>3) $app->enqueueMessage(Text::sprintf('XBMUSIC_STATION_UPDATED',$dbstid, $azstation->name));
        return $res;
    }
    
    /**
     * @name createDbStation()
     * @desc given details of an azuracast station creates a matching station in database
     * @param object $station
     * returns boolean|Exception true if ok
     */
    public function createDbStation($station) {
        $params = ComponentHelper::getParams('com_xbmusic');
        $msglevel = $params->get('msglevel',1);
        $api = new AzApi();
        $apikey = $api->getApikey();
        $azurl = $api->getAzurl();
        $apiname = $api->getApicomment();
        $uncatid = XbcommonHelper::getCatByAlias('uncategorised')->id; //TOD create stations catergory
//        XbcommonHelper::getCreateCat($catdata)
        $colarr = array('id', 'az_stid', 'title', 'alias',
            'az_url',
            'az_stream','website', 'az_player',
            'catid', 'description', 'az_info',
            'created','created_by', 'created_by_alias'
        );
        $db = $this->getDatabase();
        $values=array($db->q(0),$db->q($station->id),$db->q($station->name),$db->q($station->shortcode),
            $db->q($azurl),
            $db->q($station->listen_url), $db->q($station->url),$db->q($station->public_player_url),
            $db->q($uncatid),$db->q($station->description),$db->q(json_encode($station)),
            $db->q(Factory::getDate()->toSql()),$db->q($this->getCurrentUser()->id), $db->q('import from Azuracast')
        );
        //$db = Factory::getContainer()->get(DatabaseInterface::cl
        $query = $db->getQuery(true);
        $query->insert($db->qn('#__xbmusic_azstations'));
        $query->columns(implode(',',$db->qn($colarr)));
        $query->values(implode(',',$values));
        try {
            $db->setQuery($query);
            $res = $db->execute();            
        } catch (\Exception $e) {
            if ($msglevel>1) Factory::getApplication()->enqueueMessage($e->getCode().' '.$e->getMessage().'<br />'. $query>dump(),'Error');
            return $e;
        }
        if ($res == true) { 
            $newid = $db->insertid();
            if ($msglevel>3) Factory::getApplication()->enqueueMessage(Text::sprintf('XBMUSIC_NEW_STATION_CREATED',$newid,$station->name));
        }
        return $res; 
    }
    
    public function deleteDbStation(int $stid) {
        $params = ComponentHelper::getParams('com_xbmusic');
        $msglevel = $params->get('msglevel',1);
        $db = $this->getDatabase();
        $query = $db->getQuery(true);
        $query->delete($db->qn('#__xbmusic_azstations'));
        $query->where($db->qn('id').' = '.$db->q($stid));
        try {
            $db->setQuery($query);
            $res = $db->execute();
        } catch (\Exception $e) {
            if ($msglevel>1) Factory::getApplication()->enqueueMessage($e->getCode().' '.$e->getMessage().'<br />'. $query>dump(),'Error');
            return $e;
        }
        return $res;
        //needs to also delete stid from playlists, tracks
    }
    
    
    
    /************ FILES FUNCTIONS ************/
    
    public function readLog($logfile, $logfilter='') {
        XbmusicHelper::readlog($logfile, $logfilter);
               
    }
       
    private function readBigCsv(string $pathname) {
        //        $pathname = JPATH_ROOT.'/xbmusic-data/'.$filename;
        $result = [];
        if (file_exists($pathname)) {
            $handle = fopen($pathname, "r");
            if ($handle) {
                $headers = fgetcsv($handle, 0, ","); // Read header row
                $headcnt = count($headers);
                $result = [];
                while (($data = fgetcsv($handle, 0, ",")) !== false) {
                    if (count($data) == $headcnt) $result[] = array_combine($headers, $data);
                }
                fclose($handle);
            }
        }           
        return $result;
    }
    
    private function readSmallCsv(string $pathname) {
        //        $pathname = JPATH_ROOT.'/xbmusic-data/'.$filename;
        if (file_exists($pathname)) {
            $rows = array_map('str_getcsv', file($pathname));
            $headers = array_shift($rows);
            $headcnt = count($headers);
            foreach ($rows as $key=>$row) {
                if (count($row) != $headcnt) unset($rows[$key]);
            }
            $result = array_map(function($row) use ($headers) {
                return array_combine($headers, $row);
            }, $rows);
            return $result;
        }
        return [];
    }
    
    private function writeCsv(string $filepathname, array $data) {
        $handle = fopen($filepathname, "w");
        if ($handle) {
            $errs = [];
            foreach ($data as $row) {
                if (fputcsv($handle, $row, ",","\"","")===false) {
                    $errs[] = $row[0];
                }           
            }
            fclose($handle);
            if (!empty($errs)) Factory::getApplication()->enqueueMessage('Errors in following rows:<br />'.implode(', ',$errs),'error');
            return $errs;                  
        }
    }
    
    public function newsymlink($targ, $name) {
        $res = false;
        $targ = rtrim($targ,"/ ");
        $name = trim($name,"/ ");
        $mtype = 'Warning'; 
        $linkpath = pathinfo(JPATH_ROOT.'/xbmusic/'.$name, PATHINFO_DIRNAME);
        if (!is_dir($linkpath)) {
            if (!mkdir($linkpath)) {
                Factory::getApplication()->enqueueMessage( 'Error creating '.$linkpath,'Error');
                return false;
            }
        } 
        $linkname = JPATH_ROOT.'/xbmusic/'.$name;
        $msg = '/xbmusic/<b>'.$name.'</b> -> '.$targ.'<br />';
        if (file_exists($targ)) {;
            if (is_readable($targ)) {
                if (!file_exists($linkname)) {
                    $res = symlink($targ,$linkname);
                    if ($res) {
                        $msg .= Text::_('XBMUSIC_LINK_CREATED');
                        $mtype = 'Success';
                    } else {
                        $msg .= Text::_('XBMUSIC_ERROR_LINKING').' '.$targ.' to '.$linkname;                   
                    }
                } else {
                    $msg .= Text::_('XBMUSIC_LINK_EXISTS');
                }
            } else {
                $msg .= Text::_('XBMUSIC_TARGET_NOT_READABLE');
            }
        } else {
            $msg .= Text::_('XBMUSIC_TARGET_NOT_EXIST');
        }
        Factory::getApplication()->enqueueMessage($msg,$mtype);
        return $res;        
    }
    
    public function remsymlink( $link) {
        $msg = Text::_('Link').' <b>'.str_replace(JPATH_ROOT,'',$link).'</b> ';
        $res = false;
        $mtype = 'Warning';
        $name = str_replace(JPATH_ROOT,'',$link);
        if (is_link($link)) {
            $res = unlink($link);
            if ($res) {
                $msg .= Text::_('XBMUSIC_REMOVED_OK');
                $mtype = 'Success';
            } else {
                $msg .= Text::_('XBMUSIC_ERROR_UNLINKING');
                $mtype = 'Error';
            }
        } else {
            $msg .= Text::_('XBMUSIC_NOT_LINK');
        }
        Factory::getApplication()->enqueueMessage($msg,$mtype);
        return $res;
        
    }
    
    public function getSymlinks($path = '') {
        if ($path=='') $path = JPATH_ROOT . '/xbmusic/*';
        $result = [];
        $folders = glob($path, GLOB_ONLYDIR);
        if (!empty($folders)) {
            foreach ($folders AS $folder) {
                if (is_link($folder)) {                    
                    $result[] = array('target' => readlink($folder), 'name'=>$folder) ;
                } else {
                    $result =  array_merge($result,$this->getSymlinks($folder.'/*'));
                }
            }
        }
        return $result;
    }
    
    /**
     * @name checkTrackFiles()
     * @desc iterates through the media files and tracks checking if file has no track or track file is missing
     * 
     * @return boolean | array (true if all ok, array of missing items)
     */
    public function checkTrackFiles() {
        $res = false;
        $missingtracks = [];
        $missingfiles = [];
        // get array of existing filepaths with integer index
        $allfiles = self::recursiveGetFilename(JPATH_ROOT.'/xbmusic/');
        // get array of existing tracks with id index
        $alltracks = [];
        $missingtracks = array_diff($alltracks, $allfiles);
        $missingfiles = array_diff($allfiles, $alltracks);
        if (false)
            return $res;
    }
    
    public function recursiveGetFilename(string $folder, $ext = "mp3") {
        //$extensions = ['mp3', 'jpeg', 'png']; // Array of extensions to find
        
        // Create the directory iterator
        $dirIterator = new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS);
        // Create the recursive iterator to traverse subdirectories
        $recursiveIterator = new RecursiveIteratorIterator($dirIterator);
        // Create a regex filter to match specific extensions
        // The pattern $pattern = '/\.(jpg|jpeg|png)$/i'; matches any file ending with .jpg, .jpeg, or .png (case-insensitive)
        $pattern = '/\.('.$ext.')$/i';
        $regexIterator = new RegexIterator($recursiveIterator, $pattern, RegexIterator::GET_MATCH);
        
        $files = [];
        foreach ($regexIterator as $file) {
            $files[] = $file->getPathname();
        }
        return $files;
        
    }
    
}

